<?php

declare(strict_types=1);

namespace Proxyma\Infrastructure\Http;

use Closure;
use InflateContext;
use LengthException;
use LogicException;
use Packman\Attributes\Internal;
use Proxyma\Domain\Execution\BinaryBodyArtifact;
use Proxyma\Domain\Execution\ContentHash;
use Proxyma\Domain\Execution\RawResponseBody;
use Proxyma\Domain\Execution\ResponseBody;
use Proxyma\Domain\Execution\ResponseProfile;
use Proxyma\Infrastructure\Database\ConnectionScope;

#[Internal]
final class ResponseReader
{
    /** @var resource|null */
    private $stream = null;

    private ?string $tempPath = null;

    private ?InflateContext $inflater = null;

    private int $wire = 0;

    private int $decoded = 0;

    private string $text = '';

    private bool $finished = false;

    /**
     * @param  (Closure(string): bool)|null  $unlinker
     * @param  (Closure(string, int): bool)|null  $chmodder
     */
    public function __construct(
        private readonly ResponseProfile $profile,
        private readonly ConnectionScope $scope,
        string $encoding = '',
        private readonly ?string $tempDir = null,
        private readonly ?Closure $unlinker = null,
        private readonly ?Closure $chmodder = null,
    ) {
        $scope->assertOutsideTransaction();
        if ($tempDir !== null && ($tempDir === '' || preg_match('/[\x00-\x1f\x7f]/', $tempDir) === 1)) {
            throw new LogicException('Response sink directory must be a valid non-empty path.');
        }
        $normalized = self::normalizeEncoding($encoding);
        if ($normalized === 'gzip' || $normalized === 'deflate') {
            $inflater = inflate_init($normalized === 'gzip' ? ZLIB_ENCODING_GZIP : ZLIB_ENCODING_DEFLATE);
            if ($inflater === false) {
                throw new LogicException('Cannot create response sink.');
            }
            $this->inflater = $inflater;
        }
    }

    public function __destruct()
    {
        $this->close();
    }

    public static function normalizeEncoding(string $encoding): string
    {
        $codings = [];
        foreach (explode(',', $encoding) as $part) {
            $token = strtolower(trim($part));
            if ($token === '') {
                continue;
            }
            if ($token === 'x-gzip') {
                $token = 'gzip';
            }
            if (! in_array($token, ['identity', 'gzip', 'deflate'], true)) {
                throw new LogicException('Unsupported content encoding.');
            }
            if ($token !== 'identity') {
                $codings[] = $token;
            }
        }
        if (count($codings) > 1) {
            throw new LogicException('Unsupported content encoding.');
        }

        return $codings[0] ?? '';
    }

    public function write(string $chunk): void
    {
        if ($this->finished) {
            throw new LogicException('Response reader is already closed.');
        }
        $chunkLength = strlen($chunk);
        if ($this->wire + $chunkLength > $this->profile->maxWireBytes) {
            $this->wire += $chunkLength;
            throw new LengthException('Wire byte limit exceeded.');
        }
        $this->wire += $chunkLength;
        if ($chunkLength === 0) {
            return;
        }
        $inflater = $this->inflater;
        if ($inflater === null) {
            $this->appendDecoded($chunk);

            return;
        }
        foreach (str_split($chunk, 512) as $part) {
            $decoded = @inflate_add($inflater, $part, ZLIB_SYNC_FLUSH);
            if ($decoded === false) {
                throw new LogicException('Invalid compressed response.');
            }
            $this->appendDecoded($decoded);
        }
    }

    public function finish(): ResponseBody
    {
        if ($this->finished) {
            throw new LogicException('Response reader is already closed.');
        }
        if ($this->inflater !== null && (inflate_get_status($this->inflater) !== ZLIB_STREAM_END
            || inflate_get_read_len($this->inflater) !== $this->wire)) {
            throw new LogicException('Truncated compressed response.');
        }
        if ($this->profile->kind !== 'binary') {
            $this->finished = true;

            return new RawResponseBody($this->text);
        }
        $stream = $this->ensureStream();
        $this->finished = true;
        rewind($stream);
        $hash = hash_init('sha256');
        hash_update_stream($hash, $stream);
        $this->stream = null;
        $cleanupPath = $this->tempPath;
        $this->tempPath = null;

        return new BinaryBodyArtifact($stream, $this->decoded, new ContentHash(hash_final($hash)), $this->scope, $cleanupPath);
    }

    public function wireBytes(): int
    {
        return $this->wire;
    }

    public function decodedBytes(): int
    {
        return $this->decoded;
    }

    public function close(): void
    {
        if (! $this->finished && is_resource($this->stream)) {
            fclose($this->stream);
        }
        if (! $this->finished && $this->tempPath !== null) {
            @unlink($this->tempPath);
            $parent = dirname($this->tempPath);
            if (str_starts_with(basename($parent), 'pxm-proc-')) {
                @rmdir($parent);
            }
            $this->tempPath = null;
        }
        $this->stream = null;
        $this->finished = true;
    }

    private function appendDecoded(string $decoded): void
    {
        $decodedLength = strlen($decoded);
        if ($decodedLength === 0) {
            return;
        }
        if ($this->decoded + $decodedLength > $this->profile->maxEntityBytes) {
            $this->decoded += $decodedLength;
            throw new LengthException('Entity byte limit exceeded.');
        }
        $this->decoded += $decodedLength;
        if ($this->profile->kind === 'binary') {
            $stream = $this->ensureStream();
            if (fwrite($stream, $decoded) !== $decodedLength) {
                throw new LogicException('Response sink write failed.');
            }
        } else {
            $this->text .= $decoded;
        }
    }

    /** @return resource */
    private function ensureStream()
    {
        if (is_resource($this->stream)) {
            return $this->stream;
        }
        $this->scope->assertOutsideTransaction();
        if ($this->tempDir === null) {
            $stream = tmpfile();
            if (! is_resource($stream)) {
                throw new LogicException('Cannot create response sink.');
            }
            $this->stream = $stream;

            return $stream;
        }
        if (! is_dir($this->tempDir) && ! @mkdir($this->tempDir, 0700, true) && ! is_dir($this->tempDir)) {
            throw new LogicException('Cannot create response sink directory.');
        }
        $resolvedBase = realpath($this->tempDir);
        if ($resolvedBase === false || ! is_dir($resolvedBase)) {
            throw new LogicException('Cannot resolve response sink directory.');
        }
        $baseDir = rtrim($resolvedBase, '/\\');
        $this->assertSafeBaseDir($baseDir);
        $privateDir = null;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidateDir = $baseDir.'/pxm-proc-'.getmypid().'-'.bin2hex(random_bytes(8));
            if (@mkdir($candidateDir, 0700, false)) {
                $privateDir = $candidateDir;
                break;
            }
        }
        if ($privateDir === null || is_link($privateDir) || ! is_dir($privateDir)) {
            throw new LogicException('Cannot create private response sink directory.');
        }
        if (! $this->applyMode($privateDir, 0700) || ! $this->hasExactMode($privateDir, 0700)) {
            @rmdir($privateDir);
            throw new LogicException('Cannot secure private response sink directory.');
        }
        if (function_exists('posix_geteuid') && @fileowner($privateDir) !== posix_geteuid()) {
            @rmdir($privateDir);
            throw new LogicException('Cannot verify private response sink directory ownership.');
        }
        $stream = null;
        $path = null;
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $candidate = $privateDir.'/pxm-resp-'.bin2hex(random_bytes(16));
            $opened = @fopen($candidate, 'x+b');
            if ($opened !== false) {
                $stream = $opened;
                $path = $candidate;
                break;
            }
        }
        if ($stream === null || $path === null) {
            @rmdir($privateDir);
            throw new LogicException('Cannot create response sink.');
        }
        if (! $this->applyMode($path, 0600) || ! $this->hasExactMode($path, 0600)) {
            fclose($stream);
            @unlink($path);
            @rmdir($privateDir);
            throw new LogicException('Cannot secure response sink permissions.');
        }
        $st = @fstat($stream);
        if (
            ! is_array($st)
            || ($st['mode'] & 0170000) !== 0100000
            || ($st['mode'] & 0777) !== 0600
            || (function_exists('posix_geteuid') && $st['uid'] !== posix_geteuid())
        ) {
            fclose($stream);
            @unlink($path);
            @rmdir($privateDir);
            throw new LogicException('Cannot verify response sink file descriptor.');
        }
        $unlinked = $this->unlinker !== null
            ? ($this->unlinker)($path)
            : @unlink($path);
        if ($unlinked) {
            @rmdir($privateDir);
        } else {
            $this->tempPath = $path;
        }
        $this->stream = $stream;

        return $stream;
    }

    private function assertSafeBaseDir(string $baseDir): void
    {
        clearstatcache(true, $baseDir);
        $stat = @stat($baseDir);
        if (! is_array($stat) || ($stat['mode'] & 0170000) !== 0040000) {
            throw new LogicException('Cannot inspect response sink directory.');
        }
        $mode = $stat['mode'];
        if (($mode & 01000) === 01000) {
            return;
        }
        $ownedByCurrentUser = ! function_exists('posix_geteuid') || $stat['uid'] === posix_geteuid();
        if (! $ownedByCurrentUser || ($mode & 0022) !== 0) {
            throw new LogicException('Response sink directory permissions are unsafe.');
        }
    }

    private function applyMode(string $path, int $mode): bool
    {
        return $this->chmodder !== null
            ? ($this->chmodder)($path, $mode)
            : @chmod($path, $mode);
    }

    private function hasExactMode(string $path, int $expectedMode): bool
    {
        clearstatcache(true, $path);
        $perms = @fileperms($path);

        return is_int($perms) && ($perms & 0777) === $expectedMode;
    }
}

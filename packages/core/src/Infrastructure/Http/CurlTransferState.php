<?php

declare(strict_types=1);

namespace Proxyma\Infrastructure\Http;

use LengthException;
use Packman\Attributes\Internal;
use Proxyma\Domain\Execution\ResponseProfile;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Throwable;

/** Mutable per-transfer state shared across cURL callbacks without by-ref closure captures. */
#[Internal]
final class CurlTransferState
{
    private const array ALLOWED_RESPONSE_HEADERS = [
        'content-type',
        'content-length',
        'content-range',
        'accept-ranges',
        'content-encoding',
        'content-disposition',
        'etag',
        'last-modified',
        'location',
        'retry-after',
    ];

    public ?ResponseReader $reader = null;

    /** @var array<string, list<string>> */
    public array $headers = [];

    public int $status = 0;

    public int $headerBytes = 0;

    public bool $limit = false;

    public int $lastActivity;

    /** @var array{0: int, 1: int} */
    public array $progress = [0, 0];

    public ?TransportFailure $failure = null;

    public ?Throwable $readerError = null;

    private int $wireBytes = 0;

    private bool $prereqInvoked = false;

    public function __construct(
        private readonly ResponseProfile $responseProfile,
        private readonly ConnectionScope $scope,
        private readonly int $maxResponseBytes,
        private readonly ?string $tempDir = null,
    ) {
        $this->lastActivity = hrtime(true);
    }

    public function writeChunk(string $chunk): int
    {
        $this->lastActivity = hrtime(true);
        $chunkLength = strlen($chunk);
        try {
            $this->reader ??= $this->createReader(false);
            $projectedWire = $this->reader->wireBytes() + $chunkLength;
            if ($projectedWire > $this->maxResponseBytes) {
                $this->wireBytes = $projectedWire;
                throw new LengthException('Physical response byte limit exceeded.');
            }
            $this->reader->write($chunk);
            $this->wireBytes = $this->reader->wireBytes();
        } catch (Throwable $error) {
            $this->limit = $error instanceof LengthException;
            $this->readerError = $error;

            return 0;
        }

        return $chunkLength;
    }

    public function writeHeader(string $line): int
    {
        $this->lastActivity = hrtime(true);
        $this->headerBytes += strlen($line);
        if ($this->headerBytes > 65_536) {
            $this->limit = true;

            return 0;
        }
        if (preg_match('~^HTTP/\S+ ([0-9]{3})~', $line, $match) === 1) {
            $this->status = (int) $match[1];
            $this->headers = [];
        } elseif (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $name = strtolower(trim($name));
            if (in_array($name, self::ALLOWED_RESPONSE_HEADERS, true)) {
                $this->headers[$name][] = trim($value);
            }
        }

        return strlen($line);
    }

    public function recordProgress(int $downloaded, int $uploaded): int
    {
        if ($this->progress !== [$downloaded, $uploaded]) {
            $this->progress = [$downloaded, $uploaded];
            $this->lastActivity = hrtime(true);
        }

        return 0;
    }

    public function allowSinglePrereq(): int
    {
        if ($this->prereqInvoked) {
            return defined('CURL_PREREQFUNC_ABORT') ? CURL_PREREQFUNC_ABORT : 1;
        }
        $this->prereqInvoked = true;

        return defined('CURL_PREREQFUNC_OK') ? CURL_PREREQFUNC_OK : 0;
    }

    public function ensureReader(bool $allowEmptyEncoded = false): ResponseReader
    {
        return $this->reader ??= $this->createReader($allowEmptyEncoded);
    }

    public function wireBytes(): int
    {
        return max($this->wireBytes, $this->reader?->wireBytes() ?? 0);
    }

    private function createReader(bool $allowEmptyEncoded): ResponseReader
    {
        $encoding = $allowEmptyEncoded ? '' : implode(',', $this->headers['content-encoding'] ?? []);

        return new ResponseReader($this->responseProfile, $this->scope, $encoding, $this->tempDir);
    }
}

<?php

declare(strict_types=1);

namespace Proxyma\Infrastructure\Http;

use Closure;
use Packman\Attributes\Internal;

/** Bounded stat-keyed cache for SHA-256 verification of sealed TLS CA bundles. */
#[Internal]
final class CaBundleHashCache
{
    public const int MAX_ENTRIES = 32;

    private const int MAX_BUNDLE_BYTES = 16 * 1024 * 1024;

    private const int MIN_STAT_AGE_SECONDS = 2;

    private static ?self $shared = null;

    /** @var array<string, array{sha256: string, bytes: ?string}> */
    private array $entries = [];

    /**
     * @param  (Closure(string): (string|false))|null  $hasher
     * @param  (Closure(): int)|null  $clock
     */
    public function __construct(
        private readonly ?Closure $hasher = null,
        private readonly ?Closure $clock = null,
    ) {}

    public static function shared(): self
    {
        return self::$shared ??= new self;
    }

    public function sha256(string $path): ?string
    {
        $info = $this->statInfo($path);
        if ($info === null) {
            return null;
        }
        $cacheKey = $info['key'];
        if ($info['cacheable'] && isset($this->entries[$cacheKey])) {
            $entry = $this->entries[$cacheKey];
            unset($this->entries[$cacheKey]);
            $this->entries[$cacheKey] = $entry;

            return $entry['sha256'];
        }
        $computed = $this->hasher !== null
            ? ($this->hasher)($path)
            : @hash_file('sha256', $path);
        if (! is_string($computed)) {
            return null;
        }
        if ($info['cacheable']) {
            $this->storeEntry($cacheKey, ['sha256' => $computed, 'bytes' => null]);
        } else {
            unset($this->entries[$cacheKey]);
        }

        return $computed;
    }

    /** @return array{sha256: string, bytes: string}|null */
    public function verifiedBytes(string $path): ?array
    {
        $info = $this->statInfo($path);
        if ($info === null) {
            return null;
        }
        $cacheKey = $info['key'];
        if ($info['cacheable'] && isset($this->entries[$cacheKey]) && $this->entries[$cacheKey]['bytes'] !== null) {
            $entry = $this->entries[$cacheKey];
            unset($this->entries[$cacheKey]);
            $this->entries[$cacheKey] = $entry;

            return ['sha256' => $entry['sha256'], 'bytes' => $entry['bytes']];
        }
        $bytes = @file_get_contents($path, length: self::MAX_BUNDLE_BYTES + 1);
        if (! is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_BUNDLE_BYTES) {
            return null;
        }
        $computed = hash('sha256', $bytes);
        if ($info['cacheable']) {
            $this->storeEntry($cacheKey, ['sha256' => $computed, 'bytes' => $bytes]);
        } else {
            unset($this->entries[$cacheKey]);
        }

        return ['sha256' => $computed, 'bytes' => $bytes];
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function clear(): void
    {
        $this->entries = [];
    }

    /** @return array{key: string, cacheable: bool}|null */
    private function statInfo(string $path): ?array
    {
        clearstatcache(true, $path);
        if (! is_readable($path)) {
            return null;
        }
        $stat = @stat($path);
        if ($stat === false) {
            return null;
        }
        $now = $this->clock !== null ? ($this->clock)() : time();
        $cacheable = ($now - $stat['mtime']) >= self::MIN_STAT_AGE_SECONDS
            && ($now - $stat['ctime']) >= self::MIN_STAT_AGE_SECONDS;

        return [
            'key' => $path.'|'.$stat['mtime'].'|'.$stat['size'].'|'.$stat['ino'].'|'.$stat['ctime'],
            'cacheable' => $cacheable,
        ];
    }

    /** @param array{sha256: string, bytes: ?string} $entry */
    private function storeEntry(string $cacheKey, array $entry): void
    {
        unset($this->entries[$cacheKey]);
        if (count($this->entries) >= self::MAX_ENTRIES) {
            unset($this->entries[array_key_first($this->entries)]);
        }
        $this->entries[$cacheKey] = $entry;
    }
}

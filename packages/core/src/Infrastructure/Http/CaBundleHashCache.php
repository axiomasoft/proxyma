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

    private static ?self $shared = null;

    /** @var array<string, string> */
    private array $entries = [];

    /** @param (Closure(string): (string|false))|null $hasher */
    public function __construct(private readonly ?Closure $hasher = null) {}

    public static function shared(): self
    {
        return self::$shared ??= new self;
    }

    public function sha256(string $path): ?string
    {
        clearstatcache(true, $path);
        if (! is_readable($path)) {
            return null;
        }
        $stat = @stat($path);
        if ($stat === false) {
            return null;
        }
        $cacheKey = $path.'|'.$stat['mtime'].'|'.$stat['size'].'|'.$stat['ino'].'|'.$stat['ctime'];
        if (isset($this->entries[$cacheKey])) {
            $hash = $this->entries[$cacheKey];
            unset($this->entries[$cacheKey]);
            $this->entries[$cacheKey] = $hash;

            return $hash;
        }
        $computed = $this->hasher !== null
            ? ($this->hasher)($path)
            : @hash_file('sha256', $path);
        if (! is_string($computed)) {
            return null;
        }
        if (count($this->entries) >= self::MAX_ENTRIES) {
            unset($this->entries[array_key_first($this->entries)]);
        }
        $this->entries[$cacheKey] = $computed;

        return $computed;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    public function clear(): void
    {
        $this->entries = [];
    }
}

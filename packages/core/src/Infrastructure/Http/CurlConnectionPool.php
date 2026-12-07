<?php

declare(strict_types=1);

namespace Proxyma\Infrastructure\Http;

use CurlMultiHandle;
use Packman\Attributes\Internal;

/** Bounded per-connection-reuse-key pool of isolated cURL multi handles for HTTP/1.1 keep-alive. */
#[Internal]
final class CurlConnectionPool
{
    public const int MAX_HANDLES = 16;

    /** @var array<string, CurlMultiHandle> */
    private array $idle = [];

    public function __destruct()
    {
        $this->closeAll();
    }

    public function acquire(string $reuseKey): CurlMultiHandle
    {
        if (isset($this->idle[$reuseKey])) {
            $multi = $this->idle[$reuseKey];
            unset($this->idle[$reuseKey]);

            return $multi;
        }
        $multi = curl_multi_init();
        curl_multi_setopt($multi, CURLMOPT_MAXCONNECTS, 1);
        curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, 1);

        return $multi;
    }

    public function release(string $reuseKey, CurlMultiHandle $multi, bool $keepAlive): void
    {
        if (! $keepAlive) {
            curl_multi_close($multi);

            return;
        }
        if (isset($this->idle[$reuseKey])) {
            curl_multi_close($this->idle[$reuseKey]);
            unset($this->idle[$reuseKey]);
        }
        if (count($this->idle) >= self::MAX_HANDLES) {
            $oldestKey = array_key_first($this->idle);
            curl_multi_close($this->idle[$oldestKey]);
            unset($this->idle[$oldestKey]);
        }
        $this->idle[$reuseKey] = $multi;
    }

    public function closeAll(): void
    {
        foreach ($this->idle as $multi) {
            curl_multi_close($multi);
        }
        $this->idle = [];
    }

    public function count(): int
    {
        return count($this->idle);
    }
}

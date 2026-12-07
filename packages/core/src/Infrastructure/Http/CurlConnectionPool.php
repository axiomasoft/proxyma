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

    public const int MAX_GENERATIONS = 256;

    /** @var array<string, array{handle: CurlMultiHandle, scope: string}> */
    private array $idle = [];

    /** @var array<string, string> */
    private array $activeGeneration = [];

    public function __destruct()
    {
        $this->closeAll();
    }

    public function acquire(string $reuseKey, ?string $scopeKey = null): CurlMultiHandle
    {
        $scope = $scopeKey ?? $reuseKey;
        if (isset($this->activeGeneration[$scope]) && $this->activeGeneration[$scope] !== $reuseKey) {
            foreach ($this->idle as $idleKey => $entry) {
                if ($entry['scope'] === $scope && $idleKey !== $reuseKey) {
                    curl_multi_close($entry['handle']);
                    unset($this->idle[$idleKey]);
                }
            }
        }
        $this->recordGeneration($scope, $reuseKey);

        if (isset($this->idle[$reuseKey])) {
            $multi = $this->idle[$reuseKey]['handle'];
            unset($this->idle[$reuseKey]);

            return $multi;
        }
        $multi = curl_multi_init();
        curl_multi_setopt($multi, CURLMOPT_MAXCONNECTS, 1);
        curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, 1);

        return $multi;
    }

    public function release(string $reuseKey, CurlMultiHandle $multi, bool $keepAlive, ?string $scopeKey = null): void
    {
        $scope = $scopeKey ?? $reuseKey;
        if (! $keepAlive) {
            curl_multi_close($multi);

            return;
        }
        if (isset($this->activeGeneration[$scope]) && $this->activeGeneration[$scope] !== $reuseKey) {
            curl_multi_close($multi);

            return;
        }
        $this->recordGeneration($scope, $reuseKey);

        if (isset($this->idle[$reuseKey])) {
            curl_multi_close($this->idle[$reuseKey]['handle']);
            unset($this->idle[$reuseKey]);
        }
        if (count($this->idle) >= self::MAX_HANDLES) {
            $oldestKey = array_key_first($this->idle);
            curl_multi_close($this->idle[$oldestKey]['handle']);
            unset($this->idle[$oldestKey]);
        }
        $this->idle[$reuseKey] = ['handle' => $multi, 'scope' => $scope];
    }

    public function closeAll(): void
    {
        foreach ($this->idle as $entry) {
            curl_multi_close($entry['handle']);
        }
        $this->idle = [];
        $this->activeGeneration = [];
    }

    public function count(): int
    {
        return count($this->idle);
    }

    private function recordGeneration(string $scope, string $reuseKey): void
    {
        unset($this->activeGeneration[$scope]);
        if (count($this->activeGeneration) >= self::MAX_GENERATIONS) {
            $oldestScope = array_key_first($this->activeGeneration);
            unset($this->activeGeneration[$oldestScope]);
        }
        $this->activeGeneration[$scope] = $reuseKey;
    }
}

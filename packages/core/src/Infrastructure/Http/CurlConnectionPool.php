<?php

declare(strict_types=1);

namespace Proxyma\Infrastructure\Http;

use CurlMultiHandle;
use Packman\Attributes\Internal;
use WeakMap;

/** Bounded per-connection-reuse-key pool of isolated cURL multi handles for HTTP/1.1 keep-alive. */
#[Internal]
final class CurlConnectionPool
{
    public const int MAX_HANDLES = 16;

    public const int MAX_GENERATIONS = 256;

    /** @var array<string, array{handle: CurlMultiHandle, scope: string}> */
    private array $idle = [];

    /** @var array<string, array{reuseKey: string, token: int}> */
    private array $activeGeneration = [];

    /** @var WeakMap<CurlMultiHandle, int> */
    private WeakMap $leaseTokens;

    private int $nextToken = 0;

    public function __construct()
    {
        $this->leaseTokens = new WeakMap;
    }

    public function __destruct()
    {
        $this->closeAll();
    }

    public function recordScope(string $reuseKey, ?string $scopeKey = null): void
    {
        $this->advanceGeneration($scopeKey ?? $reuseKey, $reuseKey);
    }

    public function acquire(string $reuseKey, ?string $scopeKey = null): CurlMultiHandle
    {
        $scope = $scopeKey ?? $reuseKey;
        $token = $this->advanceGeneration($scope, $reuseKey);

        if (isset($this->idle[$reuseKey])) {
            $entry = $this->idle[$reuseKey];
            unset($this->idle[$reuseKey]);
            if ($entry['scope'] === $scope) {
                $this->leaseTokens[$entry['handle']] = $token;

                return $entry['handle'];
            }
            curl_multi_close($entry['handle']);
        }
        $multi = curl_multi_init();
        curl_multi_setopt($multi, CURLMOPT_MAXCONNECTS, 1);
        curl_multi_setopt($multi, CURLMOPT_MAX_TOTAL_CONNECTIONS, 1);
        $this->leaseTokens[$multi] = $token;

        return $multi;
    }

    public function release(string $reuseKey, CurlMultiHandle $multi, bool $keepAlive, ?string $scopeKey = null): void
    {
        $scope = $scopeKey ?? $reuseKey;
        $leaseToken = $this->leaseTokens[$multi] ?? null;
        unset($this->leaseTokens[$multi]);
        if (! $keepAlive || $leaseToken === null) {
            curl_multi_close($multi);

            return;
        }
        $current = $this->activeGeneration[$scope] ?? null;
        if ($current === null || $current['reuseKey'] !== $reuseKey || $current['token'] !== $leaseToken) {
            curl_multi_close($multi);

            return;
        }
        unset($this->activeGeneration[$scope]);
        $this->activeGeneration[$scope] = $current;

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
        $this->leaseTokens = new WeakMap;
    }

    public function count(): int
    {
        return count($this->idle);
    }

    private function advanceGeneration(string $scope, string $reuseKey): int
    {
        if (isset($this->activeGeneration[$scope])) {
            $current = $this->activeGeneration[$scope];
            unset($this->activeGeneration[$scope]);
            if ($current['reuseKey'] === $reuseKey) {
                $this->activeGeneration[$scope] = $current;

                return $current['token'];
            }
            $this->evictIdleForScope($scope);
        } elseif (count($this->activeGeneration) >= self::MAX_GENERATIONS) {
            $oldestScope = array_key_first($this->activeGeneration);
            $this->evictIdleForScope($oldestScope);
            unset($this->activeGeneration[$oldestScope]);
        }
        $token = $this->nextToken++;
        $this->activeGeneration[$scope] = ['reuseKey' => $reuseKey, 'token' => $token];

        return $token;
    }

    private function evictIdleForScope(string $scope): void
    {
        foreach ($this->idle as $idleKey => $entry) {
            if ($entry['scope'] === $scope) {
                curl_multi_close($entry['handle']);
                unset($this->idle[$idleKey]);
            }
        }
    }
}

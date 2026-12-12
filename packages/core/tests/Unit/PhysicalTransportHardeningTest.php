<?php

declare(strict_types=1);

use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\SQLiteConnection;
use Proxyma\Application\Execution\DestinationPolicy;
use Proxyma\Application\Execution\ProxyResolver;
use Proxyma\Application\Execution\WireSealer;
use Proxyma\Contracts\Admission\ClaimActivationAuthority;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\Target;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\AuthorizedWireRequest;
use Proxyma\Domain\Execution\AuthorizedWireSnapshot;
use Proxyma\Domain\Execution\ClaimCandidate;
use Proxyma\Domain\Execution\CommitLatch;
use Proxyma\Domain\Execution\ContentHash;
use Proxyma\Domain\Execution\DemandPurpose;
use Proxyma\Domain\Execution\Duration;
use Proxyma\Domain\Execution\ExecutionContext;
use Proxyma\Domain\Execution\IdempotencyClass;
use Proxyma\Domain\Execution\OperationCorrelation;
use Proxyma\Domain\Execution\OwnerRef;
use Proxyma\Domain\Execution\PreparedHeaders;
use Proxyma\Domain\Execution\RequestTimeoutPolicy;
use Proxyma\Domain\Execution\ResolvedUrl;
use Proxyma\Domain\Execution\ResponseProfile;
use Proxyma\Domain\Execution\SafeUrl;
use Proxyma\Domain\Execution\SealedWire;
use Proxyma\Domain\Execution\TlsTrustConfiguration;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Execution\WireBody;
use Proxyma\Domain\Execution\WireRequest;
use Proxyma\Domain\Health\HealthEpochMap;
use Proxyma\Domain\Policy\SubjectChain;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Http\CaBundleHashCache;
use Proxyma\Infrastructure\Http\CurlConnectionPool;
use Proxyma\Infrastructure\Http\CurlTransferState;
use Proxyma\Infrastructure\Http\DnsResolver;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;
use Psr\Log\AbstractLogger;
use Symfony\Component\Process\Process;

function transportUnitScope(): ConnectionScope
{
    $pdo = new PDO('sqlite::memory:');

    return new ConnectionScope(new SQLiteConnection($pdo, ':memory:'), new DatabaseTransactionsManager);
}

/** @return array{WireSealer, SealedWire} */
function transportUnitWire(
    ConnectionScope $scope,
    RouteKind $routeKind = RouteKind::Direct,
    string $scheme = 'https',
    ProxyProtocol $proxyProtocol = ProxyProtocol::Http,
    ?ResponseProfile $responseProfile = null,
    IdempotencyClass $idempotency = IdempotencyClass::ReadOnly,
): array {
    $sealer = new WireSealer($scope, str_repeat('k', 32));
    $tenant = new TenantKey('tenant:unit');
    $targetId = new Uuid('00000000-0000-4000-8000-000000000101');
    $endpointId = new Uuid('00000000-0000-4000-8000-000000000102');
    $url = new SafeUrl($scheme.'://origin.test/download');
    $dns = new DnsResolver($scope, static fn (): array => ['127.0.0.1']);
    $policy = new DestinationPolicy(
        dns: $dns,
        privateTargets: [$targetId->value => ['origin.test' => ['127.0.0.1']]],
        allowedPorts: [80, 443],
    );
    $target = new Target($targetId, $tenant, 'unit-target', $url->origin, 'default');
    $context = new ExecutionContext(
        operation: new OperationCorrelation(
            operationId: Uuid::random(),
            owner: new OwnerRef($tenant, 'test', 'owner-1', 'token-1', 1),
            deadlineAt: new DateTimeImmutable('+1 minute'),
        ),
        subjects: new SubjectChain(new SubjectRef($tenant, 'document', 'unit')),
        remainingSlice: Duration::milliseconds(5000),
        monotonicDeadlineNs: hrtime(true) + 5_000_000_000,
    );
    $destination = ResolvedUrl::fromPolicy($policy, $url, $context, 1000, $target);
    $proxyDest = null;
    if ($routeKind === RouteKind::Proxy) {
        $route = new Route(
            id: new Uuid('00000000-0000-4000-8000-000000000103'),
            tenantKey: $tenant,
            routeKey: 'proxy-route',
            kind: RouteKind::Proxy,
            endpointId: $endpointId,
            enabled: true,
            egress: new EgressIdentity('egress:proxy'),
            endpointRevision: 1,
        );
        $proxyDest = new ProxyResolver($dns, ['proxy.test' => ['127.0.0.1']])->resolve(
            new Endpoint($endpointId, $tenant, $proxyProtocol, 'proxy.test', 8080, revision: 1),
            1000,
        );
    } else {
        $route = new Route(
            id: new Uuid('00000000-0000-4000-8000-000000000104'),
            tenantKey: $tenant,
            routeKey: 'direct-route',
            kind: RouteKind::Direct,
            endpointId: null,
            enabled: true,
            egress: new EgressIdentity('egress:direct'),
        );
    }
    $request = new WireRequest(
        operationId: new Uuid('00000000-0000-4000-8000-000000000105'),
        physicalAttemptId: new Uuid('00000000-0000-4000-8000-000000000106'),
        targetId: $targetId,
        policyRevision: 1,
        method: 'GET',
        url: $url,
        timeouts: new RequestTimeoutPolicy(1000, 2000, 5000, 500),
        deadlineAt: new DateTimeImmutable('2099-01-01T00:00:00Z'),
        headers: new PreparedHeaders(['x-unit' => '1']),
        idempotency: $idempotency,
        purpose: DemandPurpose::Ordinary,
        responseProfile: $responseProfile ?? new ResponseProfile,
    );
    $wire = $sealer->seal($request, $route, $destination, new TlsTrustConfiguration, proxy: $proxyDest);

    return [$sealer, $wire];
}

function transportUnitCapability(ConnectionScope $scope, SealedWire $sealed): AuthorizedWireRequest
{
    $permitId = Uuid::random();
    $latch = new CommitLatch('sqlite', 'outer-unit', hrtime(true));
    $authority = new readonly class($scope, $sealed) implements ClaimActivationAuthority
    {
        public function __construct(private ConnectionScope $scope, private SealedWire $sealed) {}

        public function assertActivation(ClaimCandidate $candidate, AuthorizedWireSnapshot $snapshot): void {}

        public function assertOutsideTransaction(): void
        {
            $this->scope->assertOutsideTransaction();
        }

        public function nowMonotonicNs(): int
        {
            return hrtime(true);
        }

        public function lateRefusal(ClaimCandidate $candidate): void {}

        public function preparedWire(ClaimCandidate $candidate): SealedWire
        {
            return $this->sealed;
        }
    };
    $candidate = $latch->issueCandidate(
        permitId: $permitId,
        operationId: $sealed->request->operationId,
        physicalAttemptId: $sealed->request->physicalAttemptId,
        wireFingerprint: $sealed->request->fingerprint(),
        authorizedAt: new DateTimeImmutable('-1 second'),
        expiresAt: new DateTimeImmutable('+1 minute'),
        currentTransactionLevel: 1,
        activationAuthority: $authority,
    );
    $latch->markOutermostCommitted(0);
    $snapshot = new AuthorizedWireSnapshot(
        permitId: $permitId,
        routeId: $sealed->route->id,
        routeKind: $sealed->route->kind,
        endpointId: $sealed->route->endpointId,
        credentialVersion: 1,
        verifiedDestination: $sealed->destination,
        egress: $sealed->route->egress,
        origin: $sealed->request->url->origin,
        interpretationPolicyKey: 'default',
        healthEpochs: new HealthEpochMap([]),
        owner: new OwnerRef($sealed->route->tenantKey, 'worker', 'unit-test', str_repeat('t', 32)),
        fullFingerprint: $sealed->request->fingerprint(),
        latestStartMonotonicNs: hrtime(true) + 5_000_000_000,
    );

    return AuthorizedWireRequest::activate($candidate, $latch, 0, $sealed->request, $snapshot);
}

it('sets low-speed limits only for binary profile and enables keep-alive in cURL options', function (): void {
    $scope = transportUnitScope();
    [$sealer, $binaryWire] = transportUnitWire($scope, responseProfile: new ResponseProfile('binary'));
    [, $textWire] = transportUnitWire($scope, responseProfile: new ResponseProfile('text'));
    [, $ambiguousWire] = transportUnitWire($scope, idempotency: IdempotencyClass::AmbiguousWrite);
    $transport = new PhysicalHttpTransport($scope, $sealer);
    $optionsMethod = new ReflectionMethod($transport, 'options');

    /** @var array<int, mixed> $binaryOptions */
    $binaryOptions = $optionsMethod->invoke($transport, $binaryWire);
    /** @var array<int, mixed> $textOptions */
    $textOptions = $optionsMethod->invoke($transport, $textWire);
    /** @var array<int, mixed> $ambiguousOptions */
    $ambiguousOptions = $optionsMethod->invoke($transport, $ambiguousWire);

    expect($binaryOptions[CURLOPT_LOW_SPEED_LIMIT])->toBe(16_384)
        ->and($binaryOptions[CURLOPT_LOW_SPEED_TIME])->toBe(30)
        ->and($binaryOptions[CURLOPT_FRESH_CONNECT])->toBeFalse()
        ->and($binaryOptions[CURLOPT_FORBID_REUSE])->toBeFalse()
        ->and($binaryOptions[CURLOPT_DNS_CACHE_TIMEOUT])->toBe(0)
        ->and($textOptions)->not->toHaveKey(CURLOPT_LOW_SPEED_LIMIT)
        ->and($textOptions)->not->toHaveKey(CURLOPT_LOW_SPEED_TIME)
        ->and($ambiguousOptions[CURLOPT_FRESH_CONNECT])->toBeTrue()
        ->and($ambiguousOptions[CURLOPT_FORBID_REUSE])->toBeTrue();
});

it('omits CURLOPT_CONNECT_TO for proxied non-tunnel modes while pinning direct and CONNECT targets', function (
    RouteKind $kind,
    string $scheme,
    ProxyProtocol $protocol,
    bool $expectConnectTo,
): void {
    $scope = transportUnitScope();
    [$sealer, $wire] = transportUnitWire($scope, routeKind: $kind, scheme: $scheme, proxyProtocol: $protocol);
    $transport = new PhysicalHttpTransport($scope, $sealer);
    $optionsMethod = new ReflectionMethod($transport, 'options');

    /** @var array<int, mixed> $options */
    $options = $optionsMethod->invoke($transport, $wire);

    if ($expectConnectTo) {
        expect($options)->toHaveKey(CURLOPT_CONNECT_TO)
            ->and($options[CURLOPT_CONNECT_TO])->toBe(['origin.test:'.$wire->destination->port.':127.0.0.1:'.$wire->destination->port]);
    } else {
        expect($options)->not->toHaveKey(CURLOPT_CONNECT_TO)
            ->and($options[CURLOPT_PROXY])->not->toBe('');
    }
})->with([
    'direct HTTP' => [RouteKind::Direct, 'http', ProxyProtocol::Http, true],
    'direct HTTPS' => [RouteKind::Direct, 'https', ProxyProtocol::Http, true],
    'HTTP proxy forwarding' => [RouteKind::Proxy, 'http', ProxyProtocol::Http, false],
    'HTTPS proxy forwarding' => [RouteKind::Proxy, 'http', ProxyProtocol::Https, false],
    'SOCKS5 HTTP' => [RouteKind::Proxy, 'http', ProxyProtocol::Socks5, false],
    'SOCKS5 HTTPS' => [RouteKind::Proxy, 'https', ProxyProtocol::Socks5, false],
    'HTTP proxy CONNECT tunnel' => [RouteKind::Proxy, 'https', ProxyProtocol::Http, true],
    'HTTPS proxy CONNECT tunnel' => [RouteKind::Proxy, 'https', ProxyProtocol::Https, true],
]);

it('fails fast with Cancelled when directOnly receives a proxy route', function (): void {
    $scope = transportUnitScope();
    [$sealer, $proxyWire] = transportUnitWire($scope, routeKind: RouteKind::Proxy);
    $capability = transportUnitCapability($scope, $proxyWire);
    $transport = new PhysicalHttpTransport($scope, $sealer, directOnly: true);

    $result = $transport->sendOnce($capability);

    expect($result->failure)->toBe(TransportFailure::Cancelled)
        ->and($result->wireBytes)->toBe(0)
        ->and($capability->isConsumed())->toBeTrue();
    expect(fn (): AttemptResult => $transport->sendOnce($capability))->toThrow(LogicException::class, 'already consumed');
});

it('rejects empty or control-character tempDir in PhysicalHttpTransport constructor', function (string $badDir): void {
    $scope = transportUnitScope();
    [$sealer] = transportUnitWire($scope);

    expect(fn (): PhysicalHttpTransport => new PhysicalHttpTransport($scope, $sealer, tempDir: $badDir))
        ->toThrow(LogicException::class, 'temp directory');
})->with(['', "/tmp/bad\0dir", "/tmp/bad\ndir"]);

it('caches CA bundle SHA-256 by stat metadata, prevents same-second collisions, invalidates on mutation, and bounds entries at 32', function (): void {
    $dir = sys_get_temp_dir().'/proxyma-ca-cache-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    $hashCalls = 0;
    $now = time();
    $cache = new CaBundleHashCache(
        hasher: static function (string $path) use (&$hashCalls): string|false {
            $hashCalls++;

            return hash_file('sha256', $path);
        },
        clock: static function () use (&$now): int {
            return $now;
        },
    );

    try {
        // Same-second equal-length replacement must never serve a stale cached hit.
        $sameSecond = $dir.'/same-sec.pem';
        file_put_contents($sameSecond, 'ca-same-v1');
        expect($cache->sha256($sameSecond))->toBe(hash('sha256', 'ca-same-v1'))
            ->and($cache->count())->toBe(0);
        file_put_contents($sameSecond, 'ca-same-v2');
        expect($cache->sha256($sameSecond))->toBe(hash('sha256', 'ca-same-v2'))
            ->and($hashCalls)->toBe(2)
            ->and($cache->verifiedBytes($sameSecond))->toBe([
                'sha256' => hash('sha256', 'ca-same-v2'),
                'bytes' => 'ca-same-v2',
            ]);

        // Equal-length replacement with preserved old mtime is NOT cached while ctime is recent.
        $realClockCache = new CaBundleHashCache;
        $preservedMtimePath = $dir.'/preserved-mtime.pem';
        $oldMtime = time() - 5;
        file_put_contents($preservedMtimePath, 'ca-oldmt-1');
        touch($preservedMtimePath, $oldMtime);
        expect($realClockCache->verifiedBytes($preservedMtimePath))->toBe([
            'sha256' => hash('sha256', 'ca-oldmt-1'),
            'bytes' => 'ca-oldmt-1',
        ])->and($realClockCache->count())->toBe(0);
        file_put_contents($preservedMtimePath, 'ca-oldmt-2');
        touch($preservedMtimePath, $oldMtime);
        expect($realClockCache->verifiedBytes($preservedMtimePath))->toBe([
            'sha256' => hash('sha256', 'ca-oldmt-2'),
            'bytes' => 'ca-oldmt-2',
        ])->and($realClockCache->count())->toBe(0);

        // Aged CA bundle (both mtime and ctime >= 2 seconds old) is cached across repeated lookups.
        $first = $dir.'/ca-0.pem';
        file_put_contents($first, 'ca-bundle-v1');
        touch($first, $now - 5);
        $now += 5;
        $expectedV1 = hash('sha256', 'ca-bundle-v1');

        expect($cache->sha256($first))->toBe($expectedV1)
            ->and($cache->sha256($first))->toBe($expectedV1)
            ->and($hashCalls)->toBe(3)
            ->and($cache->count())->toBe(1);

        // Changing size invalidates the stat key immediately.
        file_put_contents($first, 'ca-bundle-v2-longer');
        touch($first, $now - 5);
        $now += 5;
        $expectedV2 = hash('sha256', 'ca-bundle-v2-longer');
        expect($cache->sha256($first))->toBe($expectedV2)
            ->and($hashCalls)->toBe(4);

        // Changing mtime into the future is not served from cache.
        touch($first, $now + 60);
        expect($cache->sha256($first))->toBe($expectedV2)
            ->and($hashCalls)->toBe(5);

        // Filling past 32 distinct aged files evicts oldest entries so cache stays strictly bounded at 32.
        for ($i = 1; $i <= 40; $i++) {
            $path = $dir."/ca-{$i}.pem";
            file_put_contents($path, "bundle-{$i}");
            touch($path, $now - 5);
        }
        $now += 5;
        for ($i = 1; $i <= 40; $i++) {
            $path = $dir."/ca-{$i}.pem";
            expect($cache->sha256($path))->toBe(hash('sha256', "bundle-{$i}"));
        }
        expect($cache->count())->toBe(CaBundleHashCache::MAX_ENTRIES)
            ->and($cache->sha256($dir.'/missing.pem'))->toBeNull();
    } finally {
        foreach (glob($dir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($dir);
    }
});

it('isolates pooled cURL multi handles by reuse key, closes on failure, and bounds capacity', function (): void {
    $pool = new CurlConnectionPool;
    try {
        $h1 = $pool->acquire('key-a');
        $pool->release('key-a', $h1, keepAlive: true);
        expect($pool->count())->toBe(1);

        $reused = $pool->acquire('key-a');
        expect($reused)->toBe($h1)->and($pool->count())->toBe(0);

        $pool->release('key-a', $reused, keepAlive: false);
        expect($pool->count())->toBe(0);

        $fresh = $pool->acquire('key-a');
        expect($fresh)->not->toBe($h1);
        $pool->release('key-a', $fresh, keepAlive: true);

        for ($i = 0; $i < 24; $i++) {
            $k = "key-{$i}";
            $pool->release($k, $pool->acquire($k), keepAlive: true);
        }
        expect($pool->count())->toBe(CurlConnectionPool::MAX_HANDLES);
    } finally {
        $pool->closeAll();
    }
    expect($pool->count())->toBe(0);
});

it('preserves range metadata only from the final response for resumable downloads', function (int $status, ?string $range): void {
    $state = new CurlTransferState(new ResponseProfile, transportUnitScope(), 65_536);
    $state->writeHeader("HTTP/1.1 103 Early Hints\r\n");
    $state->writeHeader("Content-Range: bytes 0-7/16\r\n");
    $state->writeHeader("HTTP/2 {$status}\r\n");
    $state->writeHeader("Accept-Ranges: bytes\r\n");
    $state->writeHeader("Set-Cookie: ignored=1\r\n");
    if ($range !== null) {
        $state->writeHeader("cOnTeNt-RaNgE: {$range}\r\n");
    }

    expect($state->status)->toBe($status)
        ->and($state->headers['accept-ranges'])->toBe(['bytes'])
        ->and($state->headers['content-range'] ?? [])->toBe($range === null ? [] : [$range])
        ->and($state->headers)->not->toHaveKey('set-cookie');
})->with([
    'partial response' => [206, 'bytes 8-15/16'],
    'unsatisfied range' => [416, 'bytes */16'],
    'full response' => [200, null],
]);

it('classifies CONNECT 502/503/504 as ProxyConnect and post-CONNECT-200 origin drops as Connect', function (): void {
    $scope = transportUnitScope();
    [$sealer, $proxyWire] = transportUnitWire($scope, routeKind: RouteKind::Proxy);
    $transport = new PhysicalHttpTransport($scope, $sealer);
    $classify = new ReflectionMethod($transport, 'classifyFailure');
    $state = new CurlTransferState(new ResponseProfile, $scope, 65_536);

    foreach ([502, 503, 504] as $proxyStatus) {
        expect($classify->invoke($transport, $state, $proxyWire, null, CURLE_RECV_ERROR, $proxyStatus))
            ->toBe(TransportFailure::ProxyConnect);
    }
    expect($classify->invoke($transport, $state, $proxyWire, null, CURLE_RECV_ERROR, 200))
        ->toBe(TransportFailure::Connect)
        ->and($classify->invoke($transport, $state, $proxyWire, null, CURLE_SSL_CERTPROBLEM, 0))
        ->toBe(TransportFailure::Tls);
});

it('classifies CURLE_SSL_CONNECT_ERROR using CURLINFO_SSL_VERIFYRESULT and keeps cert/pin errors as Tls', function (): void {
    $scope = transportUnitScope();
    [$sealer, $directWire] = transportUnitWire($scope, routeKind: RouteKind::Direct);
    [, $proxyWire] = transportUnitWire($scope, routeKind: RouteKind::Proxy);
    $transport = new PhysicalHttpTransport($scope, $sealer);
    $classify = new ReflectionMethod($transport, 'classifyFailure');
    $state = new CurlTransferState(new ResponseProfile, $scope, 65_536);

    // Peer reset / EOF during TLS handshake (verifyResult === 0) is retryable Connect / ProxyConnect.
    expect($classify->invoke($transport, $state, $directWire, null, CURLE_SSL_CONNECT_ERROR, 0, 0))
        ->toBe(TransportFailure::Connect)
        ->and($classify->invoke($transport, $state, $proxyWire, null, CURLE_SSL_CONNECT_ERROR, 200, 0))
        ->toBe(TransportFailure::Connect)
        ->and($classify->invoke($transport, $state, $proxyWire, null, CURLE_SSL_CONNECT_ERROR, 0, 0))
        ->toBe(TransportFailure::ProxyConnect);

    // Non-zero SSL verify result on CURLE_SSL_CONNECT_ERROR indicates certificate verification failure (Tls).
    expect($classify->invoke($transport, $state, $directWire, null, CURLE_SSL_CONNECT_ERROR, 0, 20))
        ->toBe(TransportFailure::Tls)
        ->and($classify->invoke($transport, $state, $proxyWire, null, CURLE_SSL_CONNECT_ERROR, 200, 18))
        ->toBe(TransportFailure::Tls);

    // Explicit TLS verification / pinning errors always classify as Tls regardless of verifyResult.
    $peerVerificationCode = defined('CURLE_PEER_FAILED_VERIFICATION') ? constant('CURLE_PEER_FAILED_VERIFICATION') : 51;
    foreach ([$peerVerificationCode, CURLE_SSL_CACERT, CURLE_SSL_CACERT_BADFILE, CURLE_SSL_PINNEDPUBKEYNOTMATCH] as $tlsError) {
        expect($classify->invoke($transport, $state, $directWire, null, $tlsError, 0, 0))
            ->toBe(TransportFailure::Tls);
    }
});

it('preserves download metadata headers, validates compound encodings, and pre-checks maxResponseBytes before inflation', function (): void {
    $scope = transportUnitScope();

    // 1. Download metadata headers kept; Set-Cookie stripped.
    $state = new CurlTransferState(new ResponseProfile('raw', 8192, 8192, 8192), $scope, 8192);
    $state->writeHeader("HTTP/1.1 200 OK\r\n");
    $state->writeHeader("Content-Disposition: attachment; filename=\"doc.pdf\"\r\n");
    $state->writeHeader("ETag: \"abc123\"\r\n");
    $state->writeHeader("Last-Modified: Wed, 21 Oct 2015 07:28:00 GMT\r\n");
    $state->writeHeader("Set-Cookie: session=secret\r\n");
    $state->writeHeader("Content-Encoding: identity\r\n");
    $state->writeHeader("Content-Encoding: x-gzip\r\n");

    expect($state->headers)->toHaveKeys(['content-disposition', 'etag', 'last-modified', 'content-encoding'])
        ->and($state->headers)->not->toHaveKey('set-cookie');

    $gz = gzencode('hello world');
    expect($state->writeChunk($gz))->toBe(strlen($gz))
        ->and($state->ensureReader()->finish()->bytes())->toBe('hello world');

    // 2. Multiple chained Content-Encoding headers fail closed.
    $chained = new CurlTransferState(new ResponseProfile('raw', 8192, 8192, 8192), $scope, 8192);
    $chained->writeHeader("HTTP/1.1 200 OK\r\n");
    $chained->writeHeader("Content-Encoding: gzip\r\n");
    $chained->writeHeader("Content-Encoding: deflate\r\n");
    expect($chained->writeChunk($gz))->toBe(0)
        ->and($chained->limit)->toBeFalse()
        ->and($chained->readerError)->toBeInstanceOf(LogicException::class);

    // 3. maxResponseBytes pre-check aborts BEFORE inflating a compressed chunk (prevents zip-bomb expansion).
    $bomb = gzencode(str_repeat('A', 65_536));
    $tinyLimit = strlen($bomb) - 1;
    $bounded = new CurlTransferState(new ResponseProfile('raw', 65_536, 1_048_576, 1_048_576), $scope, $tinyLimit);
    $bounded->writeHeader("HTTP/1.1 200 OK\r\n");
    $bounded->writeHeader("Content-Encoding: gzip\r\n");
    expect($bounded->writeChunk($bomb))->toBe(0)
        ->and($bounded->limit)->toBeTrue()
        ->and($bounded->reader?->decodedBytes())->toBe(0)
        ->and($bounded->wireBytes())->toBe(strlen($bomb));
    $bounded->reader?->close();

    // 4. HEAD/204/304 with Content-Encoding: gzip and empty body succeeds via allowEmptyEncoded.
    $headState = new CurlTransferState(new ResponseProfile('raw', 8192, 8192, 8192), $scope, 8192);
    $headState->writeHeader("HTTP/1.1 204 No Content\r\n");
    $headState->writeHeader("Content-Encoding: gzip\r\n");
    expect($headState->ensureReader(allowEmptyEncoded: true)->finish()->bytes())->toBe('');
});

it('forbids connection reuse for non-replayable bodies and aborts any second prereq attempt', function (): void {
    $scope = transportUnitScope();
    [$sealer, $baseWire] = transportUnitWire($scope, idempotency: IdempotencyClass::IdempotentWrite);
    $nonReplayableReq = new WireRequest(
        operationId: $baseWire->request->operationId,
        physicalAttemptId: $baseWire->request->physicalAttemptId,
        targetId: $baseWire->request->targetId,
        policyRevision: $baseWire->request->policyRevision,
        method: 'POST',
        url: $baseWire->request->url,
        timeouts: $baseWire->request->timeouts,
        deadlineAt: $baseWire->request->deadlineAt,
        headers: $baseWire->request->headers,
        body: WireBody::fromNonReplayableStream('one-shot-body'),
        idempotency: IdempotencyClass::IdempotentWrite,
        purpose: $baseWire->request->purpose,
        responseProfile: $baseWire->request->responseProfile,
    );
    $nonReplayableWire = $sealer->seal($nonReplayableReq, $baseWire->route, $baseWire->destination, $baseWire->tls);

    $transport = new PhysicalHttpTransport($scope, $sealer);
    $optionsMethod = new ReflectionMethod($transport, 'options');
    /** @var array<int, mixed> $options */
    $options = $optionsMethod->invoke($transport, $nonReplayableWire);

    expect($options[CURLOPT_FRESH_CONNECT])->toBeTrue()
        ->and($options[CURLOPT_FORBID_REUSE])->toBeTrue();

    // Absent prerequisite callback support must force fresh-connect & forbid-reuse even for reusable requests.
    [, $reusableWire] = transportUnitWire($scope, idempotency: IdempotencyClass::ReadOnly);
    $allowsReuseMethod = new ReflectionMethod($transport, 'allowsConnectionReuse');
    expect($allowsReuseMethod->invoke($transport, $reusableWire, false))->toBeFalse();
    /** @var array<int, mixed> $noPrereqOptions */
    $noPrereqOptions = $optionsMethod->invoke($transport, $reusableWire, null, null, false);
    expect($noPrereqOptions[CURLOPT_FRESH_CONNECT])->toBeTrue()
        ->and($noPrereqOptions[CURLOPT_FORBID_REUSE])->toBeTrue();

    $expectedOk = defined('CURL_PREREQFUNC_OK') ? CURL_PREREQFUNC_OK : 0;
    $expectedAbort = defined('CURL_PREREQFUNC_ABORT') ? CURL_PREREQFUNC_ABORT : 1;
    $state = new CurlTransferState(new ResponseProfile, $scope, 8192);
    expect($state->allowSinglePrereq())->toBe($expectedOk)
        ->and($state->allowSinglePrereq())->toBe($expectedAbort);
});

it('includes PreparedHeaders digest and credential identity in poolKey', function (): void {
    $scope = transportUnitScope();
    [$sealer, $baseWire] = transportUnitWire($scope);
    $transport = new PhysicalHttpTransport($scope, $sealer);
    $poolKeyMethod = new ReflectionMethod($transport, 'poolKey');

    $withAuthA = new WireRequest(
        operationId: $baseWire->request->operationId,
        physicalAttemptId: $baseWire->request->physicalAttemptId,
        targetId: $baseWire->request->targetId,
        policyRevision: 1,
        method: 'GET',
        url: $baseWire->request->url,
        timeouts: $baseWire->request->timeouts,
        deadlineAt: $baseWire->request->deadlineAt,
        headers: new PreparedHeaders(['Authorization' => 'Bearer token-a']),
        idempotency: IdempotencyClass::ReadOnly,
    );
    $withAuthB = new WireRequest(
        operationId: $baseWire->request->operationId,
        physicalAttemptId: $baseWire->request->physicalAttemptId,
        targetId: $baseWire->request->targetId,
        policyRevision: 1,
        method: 'GET',
        url: $baseWire->request->url,
        timeouts: $baseWire->request->timeouts,
        deadlineAt: $baseWire->request->deadlineAt,
        headers: new PreparedHeaders(['Authorization' => 'Bearer token-b']),
        idempotency: IdempotencyClass::ReadOnly,
    );
    $anonymous = new WireRequest(
        operationId: $baseWire->request->operationId,
        physicalAttemptId: $baseWire->request->physicalAttemptId,
        targetId: $baseWire->request->targetId,
        policyRevision: 1,
        method: 'GET',
        url: $baseWire->request->url,
        timeouts: $baseWire->request->timeouts,
        deadlineAt: $baseWire->request->deadlineAt,
        headers: new PreparedHeaders([]),
        idempotency: IdempotencyClass::ReadOnly,
    );

    $wireA = $sealer->seal($withAuthA, $baseWire->route, $baseWire->destination, $baseWire->tls);
    $wireA2 = $sealer->seal($withAuthA, $baseWire->route, $baseWire->destination, $baseWire->tls);
    $wireB = $sealer->seal($withAuthB, $baseWire->route, $baseWire->destination, $baseWire->tls);
    $wireAnon = $sealer->seal($anonymous, $baseWire->route, $baseWire->destination, $baseWire->tls);

    $keyA = $poolKeyMethod->invoke($transport, $wireA);
    $keyA2 = $poolKeyMethod->invoke($transport, $wireA2);
    $keyB = $poolKeyMethod->invoke($transport, $wireB);
    $keyAnon = $poolKeyMethod->invoke($transport, $wireAnon);

    expect($keyA)->toBe($keyA2)
        ->and($keyA)->not->toBe($keyB)
        ->and($keyA)->not->toBe($keyAnon)
        ->and($keyB)->not->toBe($keyAnon);
});

it('evicts superseded idle handles on scope rotation and discards superseded in-flight handles while keeping unrelated routes', function (): void {
    $pool = new CurlConnectionPool;
    try {
        $routeAGen1 = $pool->acquire('gen-1', 'scope-route-a');
        $routeAInFlight = $pool->acquire('gen-1', 'scope-route-a');
        $routeB = $pool->acquire('gen-b', 'scope-route-b');

        $pool->release('gen-1', $routeAGen1, keepAlive: true, scopeKey: 'scope-route-a');
        $pool->release('gen-b', $routeB, keepAlive: true, scopeKey: 'scope-route-b');
        expect($pool->count())->toBe(2);

        // Rotating scope-route-a to gen-2 immediately closes & evicts gen-1 idle handle,
        // while scope-route-b retains its pooled handle.
        $routeAGen2 = $pool->acquire('gen-2', 'scope-route-a');
        expect($pool->count())->toBe(1);

        // An in-flight gen-1 handle completing after rotation is discarded, not re-pooled.
        $pool->release('gen-1', $routeAInFlight, keepAlive: true, scopeKey: 'scope-route-a');
        expect($pool->count())->toBe(1);

        // Unrelated route still receives its exact pooled handle.
        expect($pool->acquire('gen-b', 'scope-route-b'))->toBe($routeB)
            ->and($pool->count())->toBe(0);

        $pool->release('gen-2', $routeAGen2, keepAlive: true, scopeKey: 'scope-route-a');
        expect($pool->count())->toBe(1);
    } finally {
        $pool->closeAll();
    }
});

it('rejects old A leases across A -> B -> A rotation and invalidates idle/in-flight handles on 256-scope capacity eviction', function (): void {
    $pool = new CurlConnectionPool;
    try {
        // 1. A -> B -> A rotation within the same scope rejects old A leases even though reuseKey is 'key-a' again.
        $oldA = $pool->acquire('key-a', 'scope-aba');
        $b = $pool->acquire('key-b', 'scope-aba');
        $newA = $pool->acquire('key-a', 'scope-aba');

        $pool->release('key-a', $oldA, keepAlive: true, scopeKey: 'scope-aba');
        expect($pool->count())->toBe(0);

        $pool->release('key-a', $newA, keepAlive: true, scopeKey: 'scope-aba');
        expect($pool->count())->toBe(1)
            ->and($pool->acquire('key-a', 'scope-aba'))->toBe($newA)
            ->and($pool->count())->toBe(0);

        $pool->release('key-b', $b, keepAlive: true, scopeKey: 'scope-aba');
        expect($pool->count())->toBe(0);

        // 2. Evicting a scope at MAX_GENERATIONS (256) closes its idle handles and invalidates outstanding leases.
        $evictedIdle = $pool->acquire('key-cap-0', 'scope-cap-0');
        $evictedInFlight = $pool->acquire('key-cap-0', 'scope-cap-0');
        $pool->release('key-cap-0', $evictedIdle, keepAlive: true, scopeKey: 'scope-cap-0');
        expect($pool->count())->toBe(1);

        for ($i = 1; $i <= CurlConnectionPool::MAX_GENERATIONS; $i++) {
            $pool->recordScope("key-cap-{$i}", "scope-cap-{$i}");
        }
        // scope-cap-0 was evicted from activeGeneration and its idle handle was closed.
        expect($pool->count())->toBe(0);

        // Outstanding in-flight lease from evicted scope-cap-0 is rejected.
        $pool->release('key-cap-0', $evictedInFlight, keepAlive: true, scopeKey: 'scope-cap-0');
        expect($pool->count())->toBe(0);

        // Re-acquiring scope-cap-0 mints a fresh token; old in-flight lease remains invalid if re-released.
        $reborn = $pool->acquire('key-cap-0', 'scope-cap-0');
        expect($reborn)->not->toBe($evictedIdle)
            ->and($reborn)->not->toBe($evictedInFlight);
        $pool->release('key-cap-0', $reborn, keepAlive: true, scopeKey: 'scope-cap-0');
        expect($pool->count())->toBe(1);
    } finally {
        $pool->closeAll();
    }
});

it('evicts previous idle socket when a fresh-only request dispatches after credential change', function (): void {
    $statsFile = sys_get_temp_dir().'/proxyma-fresh-evict-'.bin2hex(random_bytes(6)).'.json';
    $script = <<<'PY'
import json, socket, sys
stats_path = sys.argv[1]
srv = socket.socket()
srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
srv.bind(('127.0.0.1', 0))
srv.listen(8)
srv.settimeout(5)
print(srv.getsockname()[1], flush=True)
connections = 0
requests = 0
while requests < 3:
    try:
        conn, _ = srv.accept()
    except TimeoutError:
        break
    connections += 1
    conn.settimeout(1.5)
    while requests < 3:
        buf = b''
        try:
            while b'\r\n\r\n' not in buf:
                chunk = conn.recv(4096)
                if not chunk:
                    break
                buf += chunk
        except TimeoutError:
            break
        if not buf:
            break
        headers_part, _, rest = buf.partition(b'\r\n\r\n')
        cl = 0
        for h in headers_part.decode('latin1').split('\r\n')[1:]:
            if h.lower().startswith('content-length:'):
                cl = int(h.split(':', 1)[1].strip())
        while len(rest) < cl:
            chunk = conn.recv(cl - len(rest))
            if not chunk:
                break
            rest += chunk
        requests += 1
        conn.sendall(b'HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: keep-alive\r\n\r\nok')
    conn.close()
srv.close()
with open(stats_path, 'w') as fh:
    json.dump({'connections': connections, 'requests': requests}, fh)
PY;
    $proc = new Process(['python3', '-c', $script, $statsFile]);
    $proc->setTimeout(10);
    $proc->start();
    try {
        expect($proc->waitUntil(static fn ($type, $out): bool => trim($out) !== ''))->toBeTrue();
        $port = (int) trim($proc->getOutput());

        $scope = transportUnitScope();
        $sealer = new WireSealer($scope, str_repeat('k', 32));
        $tenant = new TenantKey('tenant:fresh-evict');
        $targetId = new Uuid('00000000-0000-4000-8000-000000000401');
        $url = new SafeUrl("http://origin.test:{$port}/item");
        $dns = new DnsResolver($scope, static fn (): array => ['127.0.0.1']);
        $policy = new DestinationPolicy($dns, [$targetId->value => ['origin.test' => ['127.0.0.1']]], [$port]);
        $target = new Target($targetId, $tenant, 'fresh-target', $url->origin, 'default');
        $context = new ExecutionContext(
            operation: new OperationCorrelation(Uuid::random(), new OwnerRef($tenant, 'test', 'owner-1', 'tok-1', 1), new DateTimeImmutable('+1 minute')),
            subjects: new SubjectChain(new SubjectRef($tenant, 'document', 'unit')),
            remainingSlice: Duration::milliseconds(5000),
            monotonicDeadlineNs: hrtime(true) + 5_000_000_000,
        );
        $destination = ResolvedUrl::fromPolicy($policy, $url, $context, 1000, $target);
        $route = new Route(new Uuid('00000000-0000-4000-8000-000000000402'), $tenant, 'direct-fresh', RouteKind::Direct, null, true, new EgressIdentity('egress:direct'));

        $makeWire = static fn (string $method, string $auth, IdempotencyClass $idempotency, ?WireBody $body = null): SealedWire => $sealer->seal(
            new WireRequest(
                operationId: Uuid::random(),
                physicalAttemptId: Uuid::random(),
                targetId: $targetId,
                policyRevision: 1,
                method: $method,
                url: $url,
                timeouts: new RequestTimeoutPolicy(1000, 2000, 5000, 500),
                deadlineAt: new DateTimeImmutable('2099-01-01T00:00:00Z'),
                headers: new PreparedHeaders(['Authorization' => $auth]),
                body: $body,
                idempotency: $idempotency,
            ),
            $route,
            $destination,
            new TlsTrustConfiguration,
        );

        $transport = new PhysicalHttpTransport($scope, $sealer);
        $pool = new ReflectionProperty($transport, 'connections')->getValue($transport);

        // 1. Reusable request with credential A pools an idle keep-alive socket.
        $r1 = $transport->sendOnce(transportUnitCapability($scope, $makeWire('GET', 'Bearer cred-a', IdempotencyClass::ReadOnly)));
        expect($r1->wasDelivered())->toBeTrue()
            ->and($pool->count())->toBe(1);

        // 2. Fresh-only (non-replayable / AmbiguousWrite) request with credential B must evict the idle cred-a socket
        //    AND run on its own separate fresh connection without pooling cred-b.
        $r2 = $transport->sendOnce(transportUnitCapability($scope, $makeWire(
            'POST',
            'Bearer cred-b',
            IdempotencyClass::AmbiguousWrite,
            WireBody::fromNonReplayableStream('one-shot'),
        )));
        expect($r2->wasDelivered())->toBeTrue()
            ->and($pool->count())->toBe(0);

        // 3. Subsequent reusable request with credential A cannot reuse the evicted socket and opens a 3rd connection.
        $r3 = $transport->sendOnce(transportUnitCapability($scope, $makeWire('GET', 'Bearer cred-a', IdempotencyClass::ReadOnly)));
        expect($r3->wasDelivered())->toBeTrue()
            ->and($pool->count())->toBe(1);

        $proc->wait();
        $stats = json_decode((string) file_get_contents($statsFile), true, flags: JSON_THROW_ON_ERROR);
        expect($stats['requests'])->toBe(3)
            ->and($stats['connections'])->toBe(3);
    } finally {
        if ($proc->isRunning()) {
            $proc->stop(0.2, 9);
        }
        @unlink($statsFile);
    }
});

it('binds SOCKS5 proxy by sealed numeric IP without colliding with origin in CURLOPT_RESOLVE', function (): void {
    $scope = transportUnitScope();
    $sealer = new WireSealer($scope, str_repeat('k', 32));
    $tenant = new TenantKey('tenant:socks-collision');
    $targetId = new Uuid('00000000-0000-4000-8000-000000000201');
    $endpointId = new Uuid('00000000-0000-4000-8000-000000000202');

    // Origin is shared.test:9090 -> 127.0.0.2; SOCKS5 proxy is ALSO shared.test:9090 -> 127.0.0.1.
    $url = new SafeUrl('http://shared.test:9090/hello');
    $originDns = new DnsResolver($scope, static fn (): array => ['127.0.0.2']);
    $proxyDns = new DnsResolver($scope, static fn (): array => ['127.0.0.1']);
    $policy = new DestinationPolicy($originDns, [$targetId->value => ['shared.test' => ['127.0.0.2']]], [9090]);
    $target = new Target($targetId, $tenant, 'shared-target', $url->origin, 'default');
    $context = new ExecutionContext(
        operation: new OperationCorrelation(Uuid::random(), new OwnerRef($tenant, 'test', 'owner-1', 'tok-1', 1), new DateTimeImmutable('+1 minute')),
        subjects: new SubjectChain(new SubjectRef($tenant, 'document', 'unit')),
        remainingSlice: Duration::milliseconds(5000),
        monotonicDeadlineNs: hrtime(true) + 5_000_000_000,
    );
    $destination = ResolvedUrl::fromPolicy($policy, $url, $context, 1000, $target);
    $route = new Route(new Uuid('00000000-0000-4000-8000-000000000203'), $tenant, 'socks-route', RouteKind::Proxy, $endpointId, true, new EgressIdentity('egress:socks'), endpointRevision: 1);

    $socksProxy = new ProxyResolver($proxyDns, ['shared.test' => ['127.0.0.1']])->resolve(new Endpoint($endpointId, $tenant, ProxyProtocol::Socks5, 'shared.test', 9090, revision: 1), 1000);
    $request = new WireRequest(
        operationId: Uuid::random(),
        physicalAttemptId: Uuid::random(),
        targetId: $targetId,
        policyRevision: 1,
        method: 'GET',
        url: $url,
        timeouts: new RequestTimeoutPolicy(1000, 2000, 5000, 500),
        deadlineAt: new DateTimeImmutable('2099-01-01T00:00:00Z'),
    );
    $socksWire = $sealer->seal($request, $route, $destination, new TlsTrustConfiguration, proxy: $socksProxy);
    $transport = new PhysicalHttpTransport($scope, $sealer);
    $optionsMethod = new ReflectionMethod($transport, 'options');

    /** @var array<int, mixed> $socksOptions */
    $socksOptions = $optionsMethod->invoke($transport, $socksWire);
    expect($socksOptions[CURLOPT_RESOLVE])->toBe(['shared.test:9090:127.0.0.2'])
        ->and($socksOptions[CURLOPT_PROXY])->toBe('socks5://127.0.0.1:9090');

    // Conflicting HTTPS proxy host:port with distinct IP fails closed before dispatch.
    $httpsProxy = new ProxyResolver($proxyDns, ['shared.test' => ['127.0.0.1']])->resolve(new Endpoint($endpointId, $tenant, ProxyProtocol::Https, 'shared.test', 9090, revision: 1), 1000);
    $httpsWire = $sealer->seal($request, $route, $destination, new TlsTrustConfiguration, proxy: $httpsProxy);
    expect(fn (): mixed => $optionsMethod->invoke($transport, $httpsWire))
        ->toThrow(LogicException::class, 'Conflicting sealed origin and HTTPS proxy');
});

it('dispatches through SOCKS5 when origin and proxy share hostname and port with distinct sealed IPs', function (): void {
    $statsFile = sys_get_temp_dir().'/proxyma-socks-collision-'.bin2hex(random_bytes(6)).'.json';
    $script = <<<'PY'
import json, socket, struct, sys
stats_path = sys.argv[1]
origin_srv = socket.socket()
origin_srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
origin_srv.bind(('127.0.0.2', 0))
origin_srv.listen(4)
port = origin_srv.getsockname()[1]

socks_srv = socket.socket()
socks_srv.setsockopt(socket.SOL_SOCKET, socket.SO_REUSEADDR, 1)
socks_srv.bind(('127.0.0.1', port))
socks_srv.listen(4)
socks_srv.settimeout(5)
origin_srv.settimeout(5)
print(port, flush=True)

sc, _ = socks_srv.accept()
sc.settimeout(3)
greeting = sc.recv(16)
sc.sendall(b'\x05\x00')
req = sc.recv(64)
atyp = req[3]
dst_ip = socket.inet_ntoa(req[4:8])
dst_port = struct.unpack('!H', req[8:10])[0]
sc.sendall(b'\x05\x00\x00\x01\x00\x00\x00\x00\x00\x00')

oc = socket.create_connection((dst_ip, dst_port), timeout=3)
upstream, _ = origin_srv.accept()
http_req = sc.recv(4096)
oc.sendall(http_req)
upstream_req = upstream.recv(4096)
upstream.sendall(b'HTTP/1.1 200 OK\r\nContent-Length: 9\r\nConnection: close\r\n\r\nsocks-ok!')
resp = oc.recv(4096)
sc.sendall(resp)
upstream.close()
oc.close()
sc.close()
socks_srv.close()
origin_srv.close()
with open(stats_path, 'w') as fh:
    json.dump({'atyp': atyp, 'dst_ip': dst_ip, 'dst_port': dst_port, 'req': upstream_req.decode('latin1')}, fh)
PY;
    $proc = new Process(['python3', '-c', $script, $statsFile]);
    $proc->setTimeout(10);
    $proc->start();
    try {
        expect($proc->waitUntil(static fn ($type, $out): bool => trim($out) !== ''))->toBeTrue();
        $port = (int) trim($proc->getOutput());

        $scope = transportUnitScope();
        $sealer = new WireSealer($scope, str_repeat('k', 32));
        $tenant = new TenantKey('tenant:socks-live');
        $targetId = new Uuid('00000000-0000-4000-8000-000000000301');
        $endpointId = new Uuid('00000000-0000-4000-8000-000000000302');
        $url = new SafeUrl("http://shared.test:{$port}/pin");
        $originDns = new DnsResolver($scope, static fn (): array => ['127.0.0.2']);
        $proxyDns = new DnsResolver($scope, static fn (): array => ['127.0.0.1']);
        $policy = new DestinationPolicy($originDns, [$targetId->value => ['shared.test' => ['127.0.0.2']]], [$port]);
        $target = new Target($targetId, $tenant, 'shared-live', $url->origin, 'default');
        $context = new ExecutionContext(
            operation: new OperationCorrelation(Uuid::random(), new OwnerRef($tenant, 'test', 'owner-1', 'tok-1', 1), new DateTimeImmutable('+1 minute')),
            subjects: new SubjectChain(new SubjectRef($tenant, 'document', 'unit')),
            remainingSlice: Duration::milliseconds(5000),
            monotonicDeadlineNs: hrtime(true) + 5_000_000_000,
        );
        $destination = ResolvedUrl::fromPolicy($policy, $url, $context, 1000, $target);
        $route = new Route(new Uuid('00000000-0000-4000-8000-000000000303'), $tenant, 'socks-live', RouteKind::Proxy, $endpointId, true, new EgressIdentity('egress:socks'), endpointRevision: 1);
        $socksProxy = new ProxyResolver($proxyDns, ['shared.test' => ['127.0.0.1']])->resolve(new Endpoint($endpointId, $tenant, ProxyProtocol::Socks5, 'shared.test', $port, revision: 1), 1000);
        $request = new WireRequest(
            operationId: Uuid::random(),
            physicalAttemptId: Uuid::random(),
            targetId: $targetId,
            policyRevision: 1,
            method: 'GET',
            url: $url,
            timeouts: new RequestTimeoutPolicy(1000, 2000, 5000, 500),
            deadlineAt: new DateTimeImmutable('2099-01-01T00:00:00Z'),
        );
        $wire = $sealer->seal($request, $route, $destination, new TlsTrustConfiguration, proxy: $socksProxy);
        $transport = new PhysicalHttpTransport($scope, $sealer);

        $result = $transport->sendOnce(transportUnitCapability($scope, $wire));
        expect($result->wasDelivered())->toBeTrue()
            ->and($result->response?->body->bytes())->toBe('socks-ok!');

        $proc->wait();
        $stats = json_decode((string) file_get_contents($statsFile), true, flags: JSON_THROW_ON_ERROR);
        expect($stats['atyp'])->toBe(1)
            ->and($stats['dst_ip'])->toBe('127.0.0.2')
            ->and($stats['dst_port'])->toBe($port)
            ->and($stats['req'])->toContain("Host: shared.test:{$port}");
    } finally {
        if ($proc->isRunning()) {
            $proc->stop(0.2, 9);
        }
        @unlink($statsFile);
    }
});

it('binds verified CA bytes via CURLOPT_CAINFO_BLOB against post-verification tampering and isolates throwing logger from warning hook', function (): void {
    $dir = sys_get_temp_dir().'/proxyma-cablob-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    $caPath = $dir.'/ca.pem';
    file_put_contents($caPath, "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n");

    $hookCalls = [];
    $loggerCalls = 0;
    $throwingLogger = new class($loggerCalls) extends AbstractLogger
    {
        public function __construct(public int &$calls) {}

        public function log($level, string|Stringable $message, array $context = []): void
        {
            $this->calls++;
            throw new RuntimeException('logger sink unavailable');
        }
    };

    try {
        $scope = transportUnitScope();
        $sealer = new WireSealer($scope, str_repeat('k', 32));
        $transport = new PhysicalHttpTransport(
            $scope,
            $sealer,
            logger: $throwingLogger,
            onTransportWarning: static function (string $message, array $context) use (&$hookCalls): void {
                $hookCalls[] = ['message' => $message, 'context' => $context];
                throw new RuntimeException('hook error');
            },
        );

        $emit = new ReflectionMethod($transport, 'emitWarning');
        $emit->invoke($transport, 'unit warning', ['code' => 'tls']);
        expect($loggerCalls)->toBe(1)
            ->and($hookCalls)->toHaveCount(1)
            ->and($hookCalls[0]['message'])->toBe('unit warning');

        [$sealer2, $baseWire] = transportUnitWire($scope, scheme: 'https');
        $tls = new TlsTrustConfiguration(
            caBundlePath: $caPath,
            caBundleSha256: ContentHash::of((string) file_get_contents($caPath)),
        );
        $wire = $sealer2->seal($baseWire->request, $baseWire->route, $baseWire->destination, $tls);
        $verify = new ReflectionMethod($transport, 'verifyTrust');
        $optionsMethod = new ReflectionMethod($transport, 'options');
        $pem = $verify->invoke($transport, $tls, true);
        /** @var array<int, mixed> $options */
        $options = $optionsMethod->invoke($transport, $wire, $pem);

        expect($options[CURLOPT_CAINFO_BLOB])->toBe((string) file_get_contents($caPath))
            ->and($options)->not->toHaveKey(CURLOPT_CAINFO);

        // Missing blob option must fail closed for both origin and proxy TLS without falling back to raw paths.
        $resolveCa = new ReflectionMethod($transport, 'resolveCaBundleOption');
        expect(fn (): mixed => $resolveCa->invoke($transport, $tls, $pem, false, 'PROXYMA_UNAVAILABLE_CAINFO_BLOB'))
            ->toThrow(LogicException::class, 'cannot bind in-memory TLS CA bundles')
            ->and(fn (): mixed => $resolveCa->invoke($transport, $tls, $pem, true, 'PROXYMA_UNAVAILABLE_PROXY_CAINFO_BLOB'))
            ->toThrow(LogicException::class, 'cannot bind in-memory TLS CA bundles')
            ->and(fn (): mixed => $resolveCa->invoke($transport, new TlsTrustConfiguration, null, false))
            ->toThrow(LogicException::class, 'CA bundle changed or is unavailable');
    } finally {
        @unlink($caPath);
        @rmdir($dir);
    }
});

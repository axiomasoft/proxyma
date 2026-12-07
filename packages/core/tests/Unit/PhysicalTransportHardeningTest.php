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
use Proxyma\Domain\Execution\AuthorizedWireRequest;
use Proxyma\Domain\Execution\AuthorizedWireSnapshot;
use Proxyma\Domain\Execution\ClaimCandidate;
use Proxyma\Domain\Execution\CommitLatch;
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
        $proxyDest = (new ProxyResolver($dns))->resolve(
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
        body: null,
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

        public function preparedWire(ClaimCandidate $candidate): ?SealedWire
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
    expect(fn () => $transport->sendOnce($capability))->toThrow(LogicException::class, 'already consumed');
});

it('rejects empty or control-character tempDir in PhysicalHttpTransport constructor', function (string $badDir): void {
    $scope = transportUnitScope();
    [$sealer] = transportUnitWire($scope);

    expect(fn (): PhysicalHttpTransport => new PhysicalHttpTransport($scope, $sealer, tempDir: $badDir))
        ->toThrow(LogicException::class, 'temp directory');
})->with(['', "/tmp/bad\0dir", "/tmp/bad\ndir"]);

it('caches CA bundle SHA-256 by stat metadata, invalidates on mutation, and bounds entries at 32', function (): void {
    $dir = sys_get_temp_dir().'/proxyma-ca-cache-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    $hashCalls = 0;
    $cache = new CaBundleHashCache(static function (string $path) use (&$hashCalls): string|false {
        $hashCalls++;

        return hash_file('sha256', $path);
    });

    try {
        $first = $dir.'/ca-0.pem';
        file_put_contents($first, 'ca-bundle-v1');
        $expectedV1 = hash('sha256', 'ca-bundle-v1');

        expect($cache->sha256($first))->toBe($expectedV1)
            ->and($cache->sha256($first))->toBe($expectedV1)
            ->and($hashCalls)->toBe(1)
            ->and($cache->count())->toBe(1);

        // Changing size invalidates the stat key immediately.
        file_put_contents($first, 'ca-bundle-v2-longer');
        $expectedV2 = hash('sha256', 'ca-bundle-v2-longer');
        expect($cache->sha256($first))->toBe($expectedV2)
            ->and($hashCalls)->toBe(2);

        // Changing mtime invalidates even if size matches.
        touch($first, time() + 60);
        expect($cache->sha256($first))->toBe($expectedV2)
            ->and($hashCalls)->toBe(3);

        // Filling past 32 distinct files evicts oldest entries so cache stays strictly bounded at 32.
        for ($i = 1; $i <= 40; $i++) {
            $path = $dir."/ca-{$i}.pem";
            file_put_contents($path, "bundle-{$i}");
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

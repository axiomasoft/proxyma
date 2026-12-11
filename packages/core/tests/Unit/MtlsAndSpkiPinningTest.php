<?php

declare(strict_types=1);

use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\SQLiteConnection;
use Packman\Config\Exceptions\InvalidConfiguration;
use Proxyma\Application\Execution\DestinationPolicy;
use Proxyma\Application\Execution\ProxyResolver;
use Proxyma\Application\Execution\WireSealer;
use Proxyma\Configuration\ProxymaOptions;
use Proxyma\Configuration\TlsOptions;
use Proxyma\Contracts\Admission\ClaimActivationAuthority;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Catalog\CanonicalOrigin;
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
use Proxyma\Domain\Execution\ProxyDestination;
use Proxyma\Domain\Execution\RequestTimeoutPolicy;
use Proxyma\Domain\Execution\ResolvedUrl;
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
use Proxyma\Infrastructure\Http\DnsResolver;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;
use Proxyma\Infrastructure\Http\TlsTrust;

/** @return array{dir: string, cert: string, key: string, spki_sha256: string, fingerprint: string} */
function createTempEphemeralTlsMaterials(string $commonName = 'localhost'): array
{
    $dir = sys_get_temp_dir().'/proxyma-mtls-test-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);

    $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    expect($key)->not->toBeFalse();

    $csr = openssl_csr_new(['commonName' => $commonName], $key);
    expect($csr)->not->toBeFalse();

    $cert = openssl_csr_sign($csr, null, $key, 2);
    expect($cert)->not->toBeFalse();

    openssl_x509_export($cert, $certPem);
    openssl_pkey_export($key, $keyPem);

    $certPath = $dir.'/cert.pem';
    $keyPath = $dir.'/key.pem';
    file_put_contents($certPath, $certPem);
    file_put_contents($keyPath, $keyPem);

    $details = openssl_pkey_get_details($key);
    $pubPem = is_array($details) ? ($details['key'] ?? '') : '';
    $stripped = str_replace(['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\r", "\n"], '', $pubPem);
    $spkiDer = base64_decode($stripped, true);
    $spkiSha256Hex = hash('sha256', (string) $spkiDer);

    return [
        'dir' => $dir,
        'cert' => $certPath,
        'key' => $keyPath,
        'spki_sha256' => $spkiSha256Hex,
        'fingerprint' => openssl_x509_fingerprint($cert, 'sha256'),
    ];
}

function cleanupTempTlsDir(string $dir): void
{
    foreach (glob($dir.'/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
}

function sqliteScope(): ConnectionScope
{
    $pdo = new PDO('sqlite::memory:');
    $connection = new SQLiteConnection($pdo, ':memory:');

    return new ConnectionScope($connection, new DatabaseTransactionsManager);
}

function policyResolvedUrl(ConnectionScope $scope, TenantKey $tenant, Uuid $targetId, SafeUrl $url, string $host, int $port): ResolvedUrl
{
    $policy = new DestinationPolicy(
        dns: new DnsResolver($scope, static fn (): array => ['127.0.0.1']),
        privateTargets: [$targetId->value => [$host => ['127.0.0.1']]],
        allowedPorts: [80, 443, $port],
    );
    $target = new Target(
        id: $targetId,
        tenantKey: $tenant,
        targetKey: 'fixture-target',
        origin: $url->origin,
        destinationPolicyKey: 'default',
    );
    $executionContext = new ExecutionContext(
        operation: new OperationCorrelation(
            operationId: Uuid::random(),
            owner: new OwnerRef($tenant, 'test', 'owner-1', 'token-1', 1),
            deadlineAt: new DateTimeImmutable('+1 minute'),
        ),
        subjects: new SubjectChain(new SubjectRef($tenant, 'document', 'fixture')),
        remainingSlice: Duration::milliseconds(5000),
        monotonicDeadlineNs: hrtime(true) + 5_000_000_000,
    );

    return ResolvedUrl::fromPolicy($policy, $url, $executionContext, 1000, $target);
}

/** @return array{WireSealer, WireRequest, Route, ResolvedUrl, ProxyDestination} */
function mtlsSealingFixture(ConnectionScope $scope, string $scheme = 'https', ProxyProtocol $proxyProtocol = ProxyProtocol::Https,
    string $proxyHost = 'proxy.test', int $proxyPort = 8443): array
{
    $sealer = new WireSealer($scope, str_repeat('k', 32));
    $tenant = new TenantKey('tenant:one');
    $targetId = new Uuid('00000000-0000-4000-8000-000000000001');
    $endpointId = new Uuid('00000000-0000-4000-8000-000000000002');
    $url = new SafeUrl($scheme.'://origin.test/v1/submit');
    $destination = policyResolvedUrl($scope, $tenant, $targetId, $url, 'origin.test', $url->origin->port);
    $route = new Route(
        id: new Uuid('00000000-0000-4000-8000-000000000003'),
        tenantKey: $tenant,
        routeKey: 'secure-proxy',
        kind: RouteKind::Proxy,
        endpointId: $endpointId,
        enabled: true,
        egress: new EgressIdentity('egress:gost'),
        endpointRevision: 1,
    );
    $proxyDest = new ProxyResolver(new DnsResolver($scope, static fn (): array => ['127.0.0.1']), [$proxyHost => ['127.0.0.1']])->resolve(
        new Endpoint($endpointId, $tenant, $proxyProtocol, $proxyHost, $proxyPort, revision: 1),
        1000,
    );
    $request = new WireRequest(
        operationId: new Uuid('00000000-0000-4000-8000-000000000004'),
        physicalAttemptId: new Uuid('00000000-0000-4000-8000-000000000005'),
        targetId: $targetId,
        policyRevision: 1,
        method: 'POST',
        url: $url,
        timeouts: new RequestTimeoutPolicy(1000, 2000, 5000, 500),
        deadlineAt: new DateTimeImmutable('2099-01-01T00:00:00Z'),
        headers: new PreparedHeaders(['x-test' => '1']),
        idempotency: IdempotencyClass::IdempotentWrite,
        purpose: DemandPurpose::Ordinary,
    );

    return [$sealer, $request, $route, $destination, $proxyDest];
}

function mtlsCapability(ConnectionScope $scope, SealedWire $sealed): AuthorizedWireRequest
{
    $permitId = Uuid::random();
    $latch = new CommitLatch('sqlite', 'outer-1', hrtime(true));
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
        owner: new OwnerRef($sealed->route->tenantKey, 'worker', 'mtls-test', str_repeat('t', 32)),
        fullFingerprint: $sealed->request->fingerprint(),
        latestStartMonotonicNs: hrtime(true) + 5_000_000_000,
    );

    return AuthorizedWireRequest::activate($candidate, $latch, 0, $sealed->request, $snapshot);
}

/**
 * @param  array{cert: string, key: string}  $serverIdentity
 * @param  array{cert: string, fingerprint: string}|null  $clientIdentity
 * @return array{resource, int, int}
 */
function mtlsLoopbackServer(array $serverIdentity, ?array $clientIdentity, int $attempts, string $expectedRequest): array
{
    $ssl = [
        'local_cert' => $serverIdentity['cert'],
        'local_pk' => $serverIdentity['key'],
        'verify_peer' => $clientIdentity !== null,
    ];
    if ($clientIdentity !== null) {
        $ssl['cafile'] = $clientIdentity['cert'];
        $ssl['peer_name'] = 'fixture-client';
        $ssl['capture_peer_cert'] = true;
    }
    $context = stream_context_create(['ssl' => $ssl]);
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
    if ($server === false) {
        throw new RuntimeException('Unable to bind loopback TLS fixture.');
    }
    $address = (string) stream_socket_get_name($server, false);
    $port = (int) substr($address, strrpos($address, ':') + 1);
    $pid = pcntl_fork();
    if ($pid < 0) {
        fclose($server);
        throw new RuntimeException('Unable to start loopback TLS fixture.');
    }
    if ($pid > 0) {
        return [$server, $port, $pid];
    }

    $received = 0;
    for ($i = 0; $i < $attempts; $i++) {
        $client = @stream_socket_accept($server, 3);
        if ($client === false) {
            break;
        }
        try {
            stream_set_timeout($client, 3);
            if (@stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER) !== true) {
                continue;
            }
            if ($clientIdentity !== null) {
                $presented = stream_context_get_options($client)['ssl']['peer_certificate'] ?? null;
                if ($presented === null || openssl_x509_fingerprint($presented, 'sha256') !== $clientIdentity['fingerprint']) {
                    continue;
                }
            }
            $line = @fgets($client, 4096);
            if (is_string($line) && str_starts_with($line, $expectedRequest)) {
                $received++;
                fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
            }
        } finally {
            fclose($client);
        }
    }

    fclose($server);
    exit($received === 1 ? 0 : 1);
}

it('validates ProxymaOptions schema parameterization and rejects invalid schema names', function (): void {
    $base = require dirname(__DIR__, 2).'/config/proxyma.php';
    $withSchema = ProxymaOptions::fromArray([...$base, 'schema' => 'tenant_egress']);
    expect($withSchema->schema)->toBe('tenant_egress');

    $defaultSchema = ProxymaOptions::fromArray($base);
    expect($defaultSchema->schema)->toBeNull();

    foreach (['', 'bad-schema', "tenant_egress\n", '1leading_digit', 'TenantEgress'] as $invalid) {
        expect(static fn (): ProxymaOptions => ProxymaOptions::fromArray([...$base, 'schema' => $invalid]))
            ->toThrow(InvalidConfiguration::class);
    }
});

it('validates TlsOptions origin_client_certs and proxy_client_certs and rejects malformed entries', function (): void {
    $options = TlsOptions::fromArray([
        'origin_bundles' => ['origin.internal' => '/etc/ssl/origin-ca.pem'],
        'proxy_bundles' => ['proxy.internal' => '/etc/ssl/proxy-ca.pem'],
        'origin_client_certs' => [
            'origin.internal' => ['cert_path' => '/run/secrets/origin/client.crt', 'key_path' => '/run/secrets/origin/client.key'],
        ],
        'proxy_client_certs' => [
            'proxy.internal' => ['cert_path' => '/run/secrets/proxy/client.crt', 'key_path' => '/run/secrets/proxy/client.key'],
        ],
    ]);

    expect($options->originClientCerts)->toBe([
        'origin.internal' => ['cert_path' => '/run/secrets/origin/client.crt', 'key_path' => '/run/secrets/origin/client.key'],
    ])->and($options->proxyClientCerts)->toBe([
        'proxy.internal' => ['cert_path' => '/run/secrets/proxy/client.crt', 'key_path' => '/run/secrets/proxy/client.key'],
    ]);

    expect(static fn (): TlsOptions => TlsOptions::fromArray(['proxy_client_certs' => ['proxy.test' => ['cert_path' => '/a.crt']]]))
        ->toThrow(InvalidConfiguration::class);
    expect(static fn (): TlsOptions => TlsOptions::fromArray(['unknown_key' => []]))
        ->toThrow(InvalidConfiguration::class);
});

it('retains the pre-mTLS wire seal when origin and proxy use only the existing CA options', function (): void {
    $scope = sqliteScope();
    [$sealer, $request, $route, $destination, $proxy] = mtlsSealingFixture($scope);
    $trust = new TlsTrustConfiguration(caBundlePath: '/issuer/ca.pem', caBundleSha256: ContentHash::of('issuer'));
    $wire = $sealer->seal($request, $route, $destination, $trust, proxyTls: $trust, proxy: $proxy);

    // Recorded using the published WireSealer and TlsTrustConfiguration at 508ac574.
    expect($wire->request->sealDigest?->hex)->toBe('cabe7ca0ffefc019040624ca0f9441b4ffab5c1e59d9a3fb9346c0abf185642e');
});

it('rejects full-certificate pins before sending', function (): void {
    $scope = sqliteScope();
    [$sealer, $request, $route, $destination, $proxy] = mtlsSealingFixture($scope);
    $trust = new TlsTrustConfiguration(pinnedCertificateSha256: ContentHash::of('certificate'));
    $wire = $sealer->seal($request, $route, $destination, $trust, proxy: $proxy);
    $transport = new PhysicalHttpTransport($scope, $sealer, cancelled: static fn (): bool => true);

    expect(fn (): AttemptResult => $transport->sendOnce(mtlsCapability($scope, $wire)))
        ->toThrow(LogicException::class, 'Certificate pins require a handshake verifier');
});

it('refuses TLS credentials and SPKI pins on a cleartext hop', function (string $scheme, ProxyProtocol $protocol, bool $onProxy, bool $useCertificate): void {
    $scope = sqliteScope();
    [$sealer, $request, $route, $destination, $proxy] = mtlsSealingFixture($scope, $scheme, $protocol);
    $trust = $useCertificate
        ? new TlsTrustConfiguration(clientCertPath: '/unused/client.pem', clientKeyPath: '/unused/client.key')
        : new TlsTrustConfiguration(pinnedPublicKeySha256: ContentHash::of('public key'));
    $wire = $sealer->seal($request, $route, $destination, $onProxy ? new TlsTrustConfiguration : $trust, proxyTls: $onProxy ? $trust : null, proxy: $proxy);
    $transport = new PhysicalHttpTransport($scope, $sealer, cancelled: static fn (): bool => true);

    expect(fn (): AttemptResult => $transport->sendOnce(mtlsCapability($scope, $wire)))
        ->toThrow(LogicException::class, 'require a TLS connection');
})->with([
    'HTTP origin with a pin' => ['http', ProxyProtocol::Https, false, false],
    'HTTP origin with a client certificate' => ['http', ProxyProtocol::Https, false, true],
    'HTTP proxy with a pin' => ['https', ProxyProtocol::Http, true, false],
    'SOCKS proxy with a client certificate' => ['https', ProxyProtocol::Socks5, true, true],
]);

it('rejects a client private key belonging to another certificate', function (): void {
    $certificate = createTempEphemeralTlsMaterials();
    $other = createTempEphemeralTlsMaterials();

    try {
        $trust = new TlsTrust(sqliteScope(), proxyClientCerts: [
            'proxy.test' => ['cert_path' => $certificate['cert'], 'key_path' => $other['key']],
        ]);
        expect(fn (): TlsTrustConfiguration => $trust->proxyConfigurationFor('proxy.test'))
            ->toThrow(InvalidArgumentException::class, 'certificate and private key do not match');
    } finally {
        cleanupTempTlsDir($certificate['dir']);
        cleanupTempTlsDir($other['dir']);
    }
});

it('resolves mTLS certificates outside transactions and binds origin and proxy TLS options', function (): void {
    $materials = createTempEphemeralTlsMaterials();
    $scope = sqliteScope();

    try {
        $trust = new TlsTrust(
            scope: $scope,
            originBundles: ['origin.test' => $materials['cert']],
            proxyBundles: ['proxy.test' => $materials['cert']],
            originClientCerts: ['origin.test' => ['cert_path' => $materials['cert'], 'key_path' => $materials['key']]],
            proxyClientCerts: ['proxy.test' => ['cert_path' => $materials['cert'], 'key_path' => $materials['key']]],
        );

        $originCfg = $trust->tlsConfigurationFor(CanonicalOrigin::of('https', 'origin.test'), Uuid::random());
        $proxyCfg = $trust->proxyConfigurationFor('proxy.test');

        expect($originCfg->clientCertPath)->toBe($materials['cert'])
            ->and($originCfg->clientKeyPath)->toBe($materials['key'])
            ->and($originCfg->clientCertSha256?->hex)->toBe(hash_file('sha256', $materials['cert']))
            ->and($originCfg->clientKeySha256?->hex)->toBe(hash_file('sha256', $materials['key']))
            ->and($proxyCfg->clientCertPath)->toBe($materials['cert'])
            ->and($proxyCfg->clientKeyPath)->toBe($materials['key'])
            ->and($proxyCfg->clientCertSha256?->hex)->toBe(hash_file('sha256', $materials['cert']))
            ->and($proxyCfg->clientKeySha256?->hex)->toBe(hash_file('sha256', $materials['key']));

        $pinnedOriginCfg = new TlsTrustConfiguration(
            caBundlePath: $originCfg->caBundlePath,
            caBundleSha256: $originCfg->caBundleSha256,
            clientCertPath: $originCfg->clientCertPath,
            clientKeyPath: $originCfg->clientKeyPath,
            clientCertSha256: $originCfg->clientCertSha256,
            clientKeySha256: $originCfg->clientKeySha256,
            pinnedPublicKeySha256: new ContentHash($materials['spki_sha256']),
        );

        [$sealer, $request, $route, $destination, $proxyDest] = mtlsSealingFixture($scope);

        $pinnedProxyCfg = new TlsTrustConfiguration(
            clientCertPath: $proxyCfg->clientCertPath,
            clientKeyPath: $proxyCfg->clientKeyPath,
            clientCertSha256: $proxyCfg->clientCertSha256,
            clientKeySha256: $proxyCfg->clientKeySha256,
            pinnedPublicKeySha256: ContentHash::of('proxy public key'),
        );
        $sealed = $sealer->seal($request, $route, $destination, $pinnedOriginCfg, proxyTls: $pinnedProxyCfg, proxy: $proxyDest);
        $transport = new PhysicalHttpTransport($scope, $sealer, cancelled: static fn (): bool => true);
        $optionsMethod = new ReflectionMethod($transport, 'options');
        /** @var array<int, mixed> $curlOptions */
        $curlOptions = $optionsMethod->invoke($transport, $sealed);

        $expectedPin = 'sha256//'.base64_encode((string) hex2bin($materials['spki_sha256']));
        expect($curlOptions[CURLOPT_PINNEDPUBLICKEY])->toBe($expectedPin)
            ->and($curlOptions[CURLOPT_PROXY_PINNEDPUBLICKEY])->toBe('sha256//'.base64_encode(hash('sha256', 'proxy public key', true)));
        expect(array_intersect([CURLOPT_SSLCERT, CURLOPT_SSLKEY, CURLOPT_PROXY_SSLCERT, CURLOPT_PROXY_SSLKEY], array_keys($curlOptions)))->toBe([]);

        $bindFile = new ReflectionMethod($transport, 'bindClientFile');
        expect(fn (): mixed => $bindFile->invoke($transport, curl_init(), 'PROXYMA_UNAVAILABLE_CURL_OPTION', $materials['key'],
            $proxyCfg->clientKeySha256, 'private key'))->toThrow(LogicException::class, 'cannot bind in-memory');

        $changed = new SealedWire($sealed->request, $route, $destination, $originCfg, proxyTls: $pinnedProxyCfg, proxy: $proxyDest);
        expect(fn () => $sealer->verify($changed))->toThrow(AdmissionRejected::class);
        $changed = new SealedWire($sealed->request, $route, $destination, $pinnedOriginCfg, proxyTls: $proxyCfg, proxy: $proxyDest);
        expect(fn () => $sealer->verify($changed))->toThrow(AdmissionRejected::class);

        $proxyOnly = $sealer->seal($request, $route, $destination, new TlsTrustConfiguration, proxyTls: $pinnedProxyCfg, proxy: $proxyDest);
        $oversizedPath = $materials['dir'].'/oversized.key';
        $oversizedFile = fopen($oversizedPath, 'wb');
        ftruncate($oversizedFile, 4 * 1024 * 1024 + 1);
        fclose($oversizedFile);
        $oversized = new TlsTrustConfiguration(
            clientCertPath: $proxyCfg->clientCertPath,
            clientKeyPath: $oversizedPath, clientCertSha256: $proxyCfg->clientCertSha256, clientKeySha256: new ContentHash(hash_file('sha256', $oversizedPath)),
        );
        $oversizedWire = $sealer->seal($request, $route, $destination, new TlsTrustConfiguration, proxyTls: $oversized, proxy: $proxyDest);
        expect(fn (): AttemptResult => $transport->sendOnce(mtlsCapability($scope, $oversizedWire)))
            ->toThrow(LogicException::class, 'Sealed client mTLS private key changed or is unavailable');

        file_put_contents($materials['key'], "\n", FILE_APPEND);
        expect(fn (): AttemptResult => $transport->sendOnce(mtlsCapability($scope, $proxyOnly)))
            ->toThrow(LogicException::class, 'Sealed client mTLS private key changed');
        file_put_contents($materials['cert'], "\n", FILE_APPEND);
        expect(fn (): AttemptResult => $transport->sendOnce(mtlsCapability($scope, $proxyOnly)))
            ->toThrow(LogicException::class, 'Sealed client mTLS certificate changed');

        $scope->connection->beginTransaction();
        try {
            expect(static fn (): TlsTrustConfiguration => $trust->proxyConfigurationFor('proxy.test'))
                ->toThrow(LogicException::class, 'transactionLevel zero');
        } finally {
            $scope->connection->rollBack();
        }
    } finally {
        cleanupTempTlsDir($materials['dir']);
    }
});

it('authenticates the origin with SPKI and presents the sealed client identity', function (): void {
    $materials = createTempEphemeralTlsMaterials();
    $client = createTempEphemeralTlsMaterials('fixture-client');
    $scope = sqliteScope();

    [$server, $port, $pid] = mtlsLoopbackServer($materials, $client, 2, 'GET /ok ');

    try {
        $sealer = new WireSealer($scope, str_repeat('s', 32));
        $transport = new PhysicalHttpTransport($scope, $sealer);

        $dispatchWithPin = static function (string $pinHex) use ($scope, $sealer, $transport, $materials, $client, $port): TransportFailure|int {
            $tenant = new TenantKey('acc:comp');
            $opId = Uuid::random();
            $attemptId = Uuid::random();
            $targetId = Uuid::random();
            $url = new SafeUrl("https://localhost:{$port}/ok");
            $destination = policyResolvedUrl($scope, $tenant, $targetId, $url, 'localhost', $port);
            $route = new Route(
                id: Uuid::random(),
                tenantKey: $tenant,
                routeKey: 'direct-tls',
                kind: RouteKind::Direct,
                endpointId: null,
                enabled: true,
                egress: new EgressIdentity('egress:direct'),
            );
            $tls = new TlsTrustConfiguration(
                caBundlePath: $materials['cert'],
                caBundleSha256: ContentHash::of((string) file_get_contents($materials['cert'])),
                clientCertPath: $client['cert'],
                clientKeyPath: $client['key'],
                clientCertSha256: new ContentHash(hash_file('sha256', $client['cert'])),
                clientKeySha256: new ContentHash(hash_file('sha256', $client['key'])),
                pinnedPublicKeySha256: new ContentHash($pinHex),
            );
            $request = new WireRequest(
                operationId: $opId,
                physicalAttemptId: $attemptId,
                targetId: $targetId,
                policyRevision: 1,
                method: 'GET',
                url: $url,
                timeouts: new RequestTimeoutPolicy(1000, 2000, 3000, 200),
                deadlineAt: new DateTimeImmutable('+1 minute'),
                headers: new PreparedHeaders([]),
                idempotency: IdempotencyClass::ReadOnly,
                purpose: DemandPurpose::Ordinary,
            );
            $sealed = $sealer->seal($request, $route, $destination, $tls);

            $capability = mtlsCapability($scope, $sealed);
            $result = $transport->sendOnce($capability);

            return $result->failure ?? ($result->response?->statusCode ?? 0);
        };

        expect($dispatchWithPin($materials['spki_sha256']))->toBe(200);
        expect($dispatchWithPin(str_repeat('0', 64)))->toBe(TransportFailure::Tls);

    } finally {
        fclose($server);
        pcntl_waitpid($pid, $status);
        cleanupTempTlsDir($client['dir']);
        cleanupTempTlsDir($materials['dir']);
    }
    expect(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0)->toBeTrue();
});

it('keeps the sealed client identity across file rotation and pins the HTTPS proxy', function (): void {
    $serverIdentity = createTempEphemeralTlsMaterials();
    $clientIdentity = createTempEphemeralTlsMaterials('fixture-client');
    [$server, $port, $pid] = mtlsLoopbackServer($serverIdentity, $clientIdentity, 3, 'POST http://127.0.0.1/v1/submit ');

    try {
        $scope = sqliteScope();
        [$sealer, $request, $route, $destination, $proxy] = mtlsSealingFixture(
            $scope, scheme: 'http', proxyHost: 'localhost', proxyPort: $port,
        );
        /** @param array{cert_path: string, key_path: string}|null $pair */
        $dispatch = static function (string $pin, ?array $pair, ?Closure $afterBind = null) use ($scope, $sealer, $request, $route, $destination, $proxy, $serverIdentity): AttemptResult {
            $trust = new TlsTrust($scope, proxyBundles: ['localhost' => $serverIdentity['cert']],
                proxyClientCerts: $pair === null ? [] : ['localhost' => $pair]);
            $resolved = $trust->proxyConfigurationFor('localhost');
            $proxyTls = new TlsTrustConfiguration(
                caBundlePath: $resolved->caBundlePath, caBundleSha256: $resolved->caBundleSha256,
                clientCertPath: $resolved->clientCertPath, clientKeyPath: $resolved->clientKeyPath,
                clientCertSha256: $resolved->clientCertSha256, clientKeySha256: $resolved->clientKeySha256,
                pinnedPublicKeySha256: new ContentHash($pin),
            );
            $wire = $sealer->seal($request, $route, $destination, new TlsTrustConfiguration, proxyTls: $proxyTls, proxy: $proxy);
            $transport = new PhysicalHttpTransport($scope, $sealer, cancelled: $afterBind);

            return $transport->sendOnce(mtlsCapability($scope, $wire));
        };

        $original = ['cert_path' => $clientIdentity['cert'], 'key_path' => $clientIdentity['key']];
        $mounted = ['cert_path' => $clientIdentity['dir'].'/mounted.crt', 'key_path' => $clientIdentity['dir'].'/mounted.key'];
        expect(copy($original['cert_path'], $mounted['cert_path']) && copy($original['key_path'], $mounted['key_path']))->toBeTrue();
        $rotated = false;
        $rotate = static function () use (&$rotated, $serverIdentity, $mounted): bool {
            if (! $rotated) {
                if (! copy($serverIdentity['cert'], $mounted['cert_path']) || ! copy($serverIdentity['key'], $mounted['key_path'])) {
                    throw new RuntimeException('Unable to rotate the loopback client identity.');
                }
                $rotated = true;
            }

            return false;
        };
        expect($dispatch($serverIdentity['spki_sha256'], $mounted, $rotate)->response?->statusCode)->toBe(200);
        expect($rotated)->toBeTrue();
        $denied = $dispatch($serverIdentity['spki_sha256'], null);
        expect($denied->failure)->toBeIn([TransportFailure::ProxyConnect, TransportFailure::Tls])
            ->and($denied->response)->toBeNull()->and($denied->wireBytes)->toBe(0);
        expect($dispatch(str_repeat('0', 64), $original)->failure)->toBe(TransportFailure::Tls);
    } finally {
        fclose($server);
        pcntl_waitpid($pid, $status);
        cleanupTempTlsDir($clientIdentity['dir']);
        cleanupTempTlsDir($serverIdentity['dir']);
    }
    expect(pcntl_wifexited($status) && pcntl_wexitstatus($status) === 0)->toBeTrue();
});

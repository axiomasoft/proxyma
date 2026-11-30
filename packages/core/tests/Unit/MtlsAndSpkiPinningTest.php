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
use Proxyma\Domain\Catalog\CanonicalOrigin;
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

function createTempEphemeralTlsMaterials(): array
{
    $dir = sys_get_temp_dir().'/proxyma-mtls-test-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);

    $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    expect($key)->not->toBeFalse();

    $csr = openssl_csr_new(['commonName' => 'localhost'], $key);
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
        origin: CanonicalOrigin::of('https', $host, $port),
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

it('validates ProxymaOptions schema parameterization and rejects invalid schema names', function (): void {
    $base = require dirname(__DIR__, 2).'/config/proxyma.php';
    $withSchema = ProxymaOptions::fromArray([...$base, 'schema' => 'ai_pxm']);
    expect($withSchema->schema)->toBe('ai_pxm');

    $defaultSchema = ProxymaOptions::fromArray($base);
    expect($defaultSchema->schema)->toBeNull();

    foreach (['', 'bad-schema', "ai_pxm\n", '1leading_digit', 'AiPxm'] as $invalid) {
        expect(static fn () => ProxymaOptions::fromArray([...$base, 'schema' => $invalid]))
            ->toThrow(InvalidConfiguration::class);
    }
});

it('validates TlsOptions origin_client_certs and proxy_client_certs and rejects malformed entries', function (): void {
    $options = TlsOptions::fromArray([
        'origin_bundles' => ['origin.internal' => '/etc/ssl/origin-ca.pem'],
        'proxy_bundles' => ['gost-egress-gateway.internal' => '/etc/ssl/proxy-ca.pem'],
        'origin_client_certs' => [
            'origin.internal' => ['cert_path' => '/run/secrets/origin/client.crt', 'key_path' => '/run/secrets/origin/client.key'],
        ],
        'proxy_client_certs' => [
            'gost-egress-gateway.internal' => ['cert_path' => '/run/secrets/proxy/client.crt', 'key_path' => '/run/secrets/proxy/client.key'],
        ],
    ]);

    expect($options->originClientCerts)->toBe([
        'origin.internal' => ['cert_path' => '/run/secrets/origin/client.crt', 'key_path' => '/run/secrets/origin/client.key'],
    ])->and($options->proxyClientCerts)->toBe([
        'gost-egress-gateway.internal' => ['cert_path' => '/run/secrets/proxy/client.crt', 'key_path' => '/run/secrets/proxy/client.key'],
    ]);

    expect(static fn () => TlsOptions::fromArray(['proxy_client_certs' => ['proxy.test' => ['cert_path' => '/a.crt']]]))
        ->toThrow(InvalidConfiguration::class);
    expect(static fn () => TlsOptions::fromArray(['unknown_key' => []]))
        ->toThrow(InvalidConfiguration::class);
});

it('resolves mTLS certificates outside transactions and binds CURLOPT_PROXY_SSLCERT/KEY and CURLOPT_PINNEDPUBLICKEY', function (): void {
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
            ->and($proxyCfg->clientKeyPath)->toBe($materials['key']);

        $pinnedOriginCfg = new TlsTrustConfiguration(
            caBundlePath: $originCfg->caBundlePath,
            pinnedCertificateSha256: new ContentHash($materials['spki_sha256']),
            caBundleSha256: $originCfg->caBundleSha256,
            clientCertPath: $originCfg->clientCertPath,
            clientKeyPath: $originCfg->clientKeyPath,
            clientCertSha256: $originCfg->clientCertSha256,
            clientKeySha256: $originCfg->clientKeySha256,
        );

        $sealer = new WireSealer($scope, str_repeat('k', 32));
        $tenant = new TenantKey('acc:comp');
        $targetId = Uuid::random();
        $endpointId = Uuid::random();
        $url = new SafeUrl('https://origin.test/v1/submit');
        $destination = policyResolvedUrl($scope, $tenant, $targetId, $url, 'origin.test', 443);
        $route = new Route(
            id: Uuid::random(),
            tenantKey: $tenant,
            routeKey: 'gost-proxy',
            kind: RouteKind::Proxy,
            endpointId: $endpointId,
            enabled: true,
            egress: new EgressIdentity('egress:gost'),
            endpointRevision: 1,
        );
        $proxyDest = (new ProxyResolver(new DnsResolver($scope, static fn (): array => ['127.0.0.1'])))->resolve(
            new Endpoint($endpointId, $tenant, ProxyProtocol::Https, 'proxy.test', 8443, revision: 1),
            1000,
        );
        $request = new WireRequest(
            operationId: Uuid::random(),
            physicalAttemptId: Uuid::random(),
            targetId: $targetId,
            policyRevision: 1,
            method: 'POST',
            url: $url,
            timeouts: new RequestTimeoutPolicy(1000, 2000, 5000, 500),
            deadlineAt: new DateTimeImmutable('+1 minute'),
            headers: new PreparedHeaders(['x-test' => '1']),
            body: null,
            idempotency: IdempotencyClass::IdempotentWrite,
            purpose: DemandPurpose::Ordinary,
        );

        $sealed = $sealer->seal($request, $route, $destination, $pinnedOriginCfg, proxyTls: $proxyCfg, proxy: $proxyDest);
        $transport = new PhysicalHttpTransport($scope, $sealer);
        $optionsMethod = new ReflectionMethod($transport, 'options');
        /** @var array<int, mixed> $curlOptions */
        $curlOptions = $optionsMethod->invoke($transport, $sealed);

        $expectedPin = 'sha256//'.base64_encode((string) hex2bin($materials['spki_sha256']));
        expect($curlOptions[CURLOPT_PINNEDPUBLICKEY])->toBe($expectedPin)
            ->and($curlOptions[CURLOPT_SSLCERT])->toBe($materials['cert'])
            ->and($curlOptions[CURLOPT_SSLKEY])->toBe($materials['key'])
            ->and($curlOptions[CURLOPT_PROXY_SSLCERT])->toBe($materials['cert'])
            ->and($curlOptions[CURLOPT_PROXY_SSLKEY])->toBe($materials['key']);

        $scope->connection->beginTransaction();
        try {
            expect(static fn () => $trust->proxyConfigurationFor('proxy.test'))
                ->toThrow(LogicException::class, 'transactionLevel zero');
        } finally {
            $scope->connection->rollBack();
        }
    } finally {
        cleanupTempTlsDir($materials['dir']);
    }
});

it('verifies SPKI pin against a real loopback TLS server without throwing LogicException on mismatch', function (): void {
    $materials = createTempEphemeralTlsMaterials();
    $scope = sqliteScope();

    $ctx = stream_context_create([
        'ssl' => [
            'local_cert' => $materials['cert'],
            'local_pk' => $materials['key'],
            'verify_peer' => false,
        ],
    ]);
    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
    expect($server)->not->toBeFalse();
    $serverName = stream_socket_get_name($server, false);
    $port = (int) substr((string) $serverName, strrpos((string) $serverName, ':') + 1);

    try {
        $pid = function_exists('pcntl_fork') ? pcntl_fork() : -1;
        if ($pid === 0) {
            for ($i = 0; $i < 2; $i++) {
                $client = @stream_socket_accept($server, 5);
                if (is_resource($client)) {
                    $cryptoOk = @stream_socket_enable_crypto($client, true, STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER);
                    if ($cryptoOk === true) {
                        @fread($client, 1024);
                        @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok");
                    }
                    @fclose($client);
                }
            }
            exit(0);
        }

        expect($pid)->toBeGreaterThan(0);

        $sealer = new WireSealer($scope, str_repeat('s', 32));
        $transport = new PhysicalHttpTransport($scope, $sealer);

        $dispatchWithPin = static function (string $pinHex) use ($scope, $sealer, $transport, $materials, $port): TransportFailure|int {
            $tenant = new TenantKey('acc:comp');
            $opId = Uuid::random();
            $attemptId = Uuid::random();
            $targetId = Uuid::random();
            $permitId = Uuid::random();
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
                pinnedCertificateSha256: new ContentHash($pinHex),
                caBundleSha256: ContentHash::of((string) file_get_contents($materials['cert'])),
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
                body: null,
                idempotency: IdempotencyClass::ReadOnly,
                purpose: DemandPurpose::Ordinary,
            );
            $sealed = $sealer->seal($request, $route, $destination, $tls);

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

                public function preparedWire(ClaimCandidate $candidate): ?SealedWire
                {
                    return $this->sealed;
                }
            };
            $candidate = $latch->issueCandidate(
                permitId: $permitId,
                operationId: $opId,
                physicalAttemptId: $attemptId,
                wireFingerprint: $sealed->request->fingerprint(),
                authorizedAt: new DateTimeImmutable('-1 second'),
                expiresAt: new DateTimeImmutable('+1 minute'),
                currentTransactionLevel: 1,
                activationAuthority: $authority,
            );
            $latch->markOutermostCommitted(0);
            $snapshot = new AuthorizedWireSnapshot(
                permitId: $permitId,
                routeId: $route->id,
                routeKind: $route->kind,
                endpointId: $route->endpointId,
                credentialVersion: 1,
                verifiedDestination: $destination,
                egress: $route->egress,
                origin: $url->origin,
                interpretationPolicyKey: 'default',
                healthEpochs: new HealthEpochMap([]),
                owner: new OwnerRef($tenant, 'worker', 'mtls-test', str_repeat('t', 32)),
                fullFingerprint: $sealed->request->fingerprint(),
                latestStartMonotonicNs: hrtime(true) + 5_000_000_000,
            );
            $capability = AuthorizedWireRequest::activate($candidate, $latch, 0, $sealed->request, $snapshot);
            $result = $transport->sendOnce($capability);

            return $result->failure ?? ($result->response?->statusCode ?? 0);
        };

        expect($dispatchWithPin($materials['spki_sha256']))->toBe(200);
        expect($dispatchWithPin(str_repeat('0', 64)))->toBe(TransportFailure::Tls);

        pcntl_waitpid($pid, $status);
    } finally {
        @fclose($server);
        cleanupTempTlsDir($materials['dir']);
    }
});

it('CommitLatch refuses open database transactions when marking outermost commit', function (): void {
    $latch = new CommitLatch('pgsql', 'tx-token-1', hrtime(true));

    expect(static fn () => $latch->markOutermostCommitted(1))
        ->toThrow(LogicException::class, 'transactionLevel reaches 0');

    $latch->markOutermostCommitted(0);
    expect($latch->isCommitted())->toBeTrue();
});

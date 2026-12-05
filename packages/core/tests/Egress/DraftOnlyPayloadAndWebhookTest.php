<?php

declare(strict_types=1);

use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\SQLiteConnection;
use Proxyma\Application\Execution\DestinationPolicy;
use Proxyma\Application\Execution\WireSealer;
use Proxyma\Configuration\ProxymaOptions;
use Proxyma\Contracts\Admission\ClaimActivationAuthority;
use Proxyma\Domain\Catalog\CanonicalOrigin;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\RouteProfile;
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
use Proxyma\Domain\Execution\SafeUrl;
use Proxyma\Domain\Execution\SealedWire;
use Proxyma\Domain\Execution\TlsTrustConfiguration;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Execution\WireBody;
use Proxyma\Domain\Execution\WireRequest;
use Proxyma\Domain\Health\HealthEpochMap;
use Proxyma\Domain\Policy\SubjectChain;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Egress\Guards\DraftOnlyPayloadGuard;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Http\DnsResolver;
use Proxyma\Infrastructure\Http\PhysicalHttpTransport;
use Proxyma\Tls\GostMtlsProfileRegistry;
use Proxyma\Webhooks\FileWebhookReplayStore;
use Proxyma\Webhooks\Gost34102012Verifier;
use Proxyma\Webhooks\PxmWebhookVerifier;

/**
 * Convert an OpenSSL ASN.1 DER ECDSA P-256 signature to RFC 7515 64-byte raw `R || S`.
 */
function derToRawEcdsaP256(string $der): string
{
    $pos = 0;
    expect(ord($der[$pos++]))->toBe(0x30); // SEQUENCE
    $seqLen = ord($der[$pos++]);
    if (($seqLen & 0x80) !== 0) {
        $pos += ($seqLen & 0x7F);
    }

    $readInt32 = static function (string $bytes, int &$offset): string {
        expect(ord($bytes[$offset++]))->toBe(0x02); // INTEGER
        $len = ord($bytes[$offset++]);
        $raw = substr($bytes, $offset, $len);
        $offset += $len;
        $raw = ltrim($raw, "\x00");

        return str_pad($raw, 32, "\x00", STR_PAD_LEFT);
    };

    $r = $readInt32($der, $pos);
    $s = $readInt32($der, $pos);

    return $r.$s;
}

function cleanupTempDirRecursive(string $dir): void
{
    if (! is_dir($dir)) {
        return;
    }
    foreach (glob($dir.'/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
}

/**
 * Build an authorized single-use capability for `PhysicalHttpTransport::sendOnce()` without Postgres.
 *
 * @param  array<string, string>  $headers
 */
function buildAuthorizedHttpCapability(
    ConnectionScope $scope,
    WireSealer $sealer,
    int $port,
    string $method,
    string $path,
    ?string $body,
    string $tenantId = 'tenant-100',
    string $routeKey = 'bank-openapi-draft',
    string $egressKey = 'egress:bank-gost',
    string $destinationPolicyKey = 'bank_draft',
    bool $draftOnly = false,
    array $headers = ['Content-Type' => 'application/json'],
): AuthorizedWireRequest {
    $tenant = new TenantKey($tenantId);
    $opId = Uuid::random();
    $attemptId = Uuid::random();
    $targetId = Uuid::random();
    $permitId = Uuid::random();
    $url = new SafeUrl("http://127.0.0.1:{$port}{$path}");

    $dns = new DnsResolver($scope, static fn (): array => ['127.0.0.1']);
    $policy = new DestinationPolicy(
        dns: $dns,
        privateTargets: [$targetId->value => ['127.0.0.1' => ['127.0.0.1']]],
        allowedPorts: [80, 443, $port],
    );
    $target = new Target(
        id: $targetId,
        tenantKey: $tenant,
        targetKey: 'bank-openapi',
        origin: CanonicalOrigin::of('http', '127.0.0.1', $port),
        destinationPolicyKey: $destinationPolicyKey,
    );
    $context = new ExecutionContext(
        operation: new OperationCorrelation(
            operationId: $opId,
            owner: new OwnerRef($tenant, 'worker', 'egress-test', str_repeat('t', 32), 1),
            deadlineAt: new DateTimeImmutable('+1 minute'),
        ),
        subjects: new SubjectChain(new SubjectRef($tenant, 'gateway', 'bank')),
        remainingSlice: Duration::milliseconds(5000),
        monotonicDeadlineNs: hrtime(true) + 5_000_000_000,
    );
    $destination = ResolvedUrl::fromPolicy($policy, $url, $context, 1000, $target);
    $route = new Route(
        id: Uuid::random(),
        tenantKey: $tenant,
        routeKey: $routeKey,
        kind: RouteKind::Direct,
        endpointId: null,
        enabled: true,
        egress: new EgressIdentity($egressKey),
    );
    $request = new WireRequest(
        operationId: $opId,
        physicalAttemptId: $attemptId,
        targetId: $targetId,
        policyRevision: 1,
        method: $method,
        url: $url,
        timeouts: new RequestTimeoutPolicy(1000, 2000, 3000, 200),
        deadlineAt: new DateTimeImmutable('+1 minute'),
        headers: new PreparedHeaders($headers),
        body: $body === null ? null : WireBody::fromString($body),
        idempotency: IdempotencyClass::IdempotentWrite,
        purpose: DemandPurpose::Ordinary,
        draftOnly: $draftOnly,
    );
    $sealed = $sealer->seal($request, $route, $destination, new TlsTrustConfiguration);

    $latch = new CommitLatch('sqlite', 'outer-egress', hrtime(true));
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
        owner: new OwnerRef($tenant, 'worker', 'egress-test', str_repeat('t', 32)),
        fullFingerprint: $sealed->request->fingerprint(),
        latestStartMonotonicNs: hrtime(true) + 5_000_000_000,
    );

    return AuthorizedWireRequest::activate($candidate, $latch, 0, $sealed->request, $snapshot);
}

it('blocks outbound signing and direct payment execution endpoints with 403 PXM_SIGNING_FORBIDDEN', function (): void {
    $guard = new DraftOnlyPayloadGuard;

    $forbiddenUris = [
        '/v1/payments/123/sign',
        '/v1/payments/123/sign/',
        '/api/execute-payment',
        '/api/execute-payment?mode=fast',
        'https://bank.example/v1/operation-upload/sign',
        '/v2/orders/987/confirm',
        '/v1/payments/execute?mode=fast',
        '/api/v1/submit-signed',
        '/v1/payments/123/%73%69%67%6e', // percent-encoded /sign
    ];

    foreach ($forbiddenUris as $uri) {
        $decision = $guard->guard('POST', $uri, ['amount' => '122000.00'], draftOnly: true);
        expect($decision['allowed'])->toBeFalse()
            ->and($decision['status'])->toBe(403)
            ->and($decision['error_code'])->toBe('PXM_SIGNING_FORBIDDEN');

        try {
            $guard->assertAllowedAndSanitize('POST', $uri, ['amount' => '122000.00'], draftOnly: true);
            test()->fail("Expected 403 PXM_SIGNING_FORBIDDEN for URI [$uri].");
        } catch (RuntimeException $e) {
            expect($e->getCode())->toBe(403)
                ->and($e->getMessage())->toContain('PXM_SIGNING_FORBIDDEN');
        }
    }
});

it('preserves clean JSON byte-for-byte and strips signature fields without corrupting empty objects or large integers', function (): void {
    $guard = new DraftOnlyPayloadGuard;

    // 1. Clean draft payload with empty object `{}`, decimal precision, and 64-bit+ integers MUST be returned byte-for-byte untouched.
    $cleanJson = "{\n  \"paymentId\": \"pay-clean-001\",\n  \"metadata\": {},\n  \"tags\": [],\n  \"sequence\": 9007199254740993,\n  \"maxInt64\": 9223372036854775807,\n  \"uint64Max\": 18446744073709551615,\n  \"hugeRef\": 12345678901234567890,\n  \"amount\": 122000.00\n}";
    $cleanResult = $guard->assertAllowedAndSanitize('POST', '/v1/payment-drafts', $cleanJson, draftOnly: true);
    expect($cleanResult['body'])->toBe($cleanJson)
        ->and($cleanResult['stripped_fields'])->toBe([]);

    // 2. Payload WITH signature/OTP fields (including unicode-escaped key and object emptied by stripping)
    // strips ONLY forbidden fields while preserving `{}` as `{}` and large integers verbatim as JSON numbers.
    $dirtyJson = '{'
        .'"paymentId":"pay-001",'
        .'"metadata":{},'
        .'"sequence":9007199254740993,'
        .'"uint64Max":18446744073709551615,'
        .'"hugeRef":12345678901234567890,'
        .'"digestSignatures":["MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8A"],'
        .'"\u006f\u0074\u0070Code":"654321",'
        .'"onlySig":{"otpCode":"999999"},'
        .'"nested":{"document":{"purpose":"Invoice #42","emptyCtx":{},"cmsSignature":"MIAGCSqGSIb3DQEHAqCAMIACAQExDzAN","attachments":[{"name":"order.xml","detachedSignature":"MIIEowIBAAKCAQEA"}]}}'
        .'}';

    $result = $guard->assertAllowedAndSanitize('POST', '/v1/payment-drafts', $dirtyJson, draftOnly: true);
    expect($result['body'])->toBeString();
    $sanitized = (string) $result['body'];

    expect($sanitized)
        ->toContain('"metadata":{}')
        ->toContain('"onlySig":{}')
        ->toContain('"emptyCtx":{}')
        ->toContain('"sequence":9007199254740993')
        ->toContain('"uint64Max":18446744073709551615')
        ->toContain('"hugeRef":12345678901234567890')
        ->not->toContain('digestSignatures')
        ->not->toContain('cmsSignature')
        ->not->toContain('detachedSignature')
        ->not->toContain('otpCode')
        ->not->toContain('654321')
        ->not->toContain('999999');

    $decoded = json_decode($sanitized, false, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    expect($decoded->metadata)->toBeInstanceOf(stdClass::class)
        ->and($decoded->onlySig)->toBeInstanceOf(stdClass::class)
        ->and($decoded->nested->document->emptyCtx)->toBeInstanceOf(stdClass::class)
        ->and($decoded->sequence)->toBe(9007199254740993)
        ->and((string) $decoded->uint64Max)->toBe('18446744073709551615')
        ->and((string) $decoded->hugeRef)->toBe('12345678901234567890')
        ->and($result['stripped_fields'])->toContain(
            'digestSignatures',
            'otpCode',
            'onlySig.otpCode',
            'nested.document.cmsSignature',
            'nested.document.attachments.0.detachedSignature',
        );
});

it('enforces DraftOnlyPayloadGuard inside PhysicalHttpTransport before bytes leave the socket for draft_only profiles', function (): void {
    // Validate ProxymaOptions & RouteProfile draft_only configuration binding.
    $baseConfig = require dirname(__DIR__, 2).'/config/proxyma.php';
    $compiledOptions = ProxymaOptions::fromArray([
        ...$baseConfig,
        'egress' => ['draft_only_profiles' => ['bank-openapi-draft']],
    ]);
    expect($compiledOptions->egress->draftOnlyProfiles)->toBe(['bank-openapi-draft']);

    $routeProfile = new RouteProfile(
        id: Uuid::random(),
        tenantKey: new TenantKey('tenant-100'),
        profileKey: 'bank-openapi-draft',
        memberRouteIds: [Uuid::random()],
        draftOnly: true,
    );
    expect($routeProfile->draftOnly)->toBeTrue();

    // Stand up a real local loopback HTTP server to inspect actual bytes arriving on the wire.
    $tmpDir = sys_get_temp_dir().'/proxyma-draft-transport-'.bin2hex(random_bytes(6));
    mkdir($tmpDir, 0700, true);
    $logFile = $tmpDir.'/received.jsonl';

    $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    expect($server)->not->toBeFalse();
    $serverName = (string) stream_socket_get_name($server, false);
    $port = (int) substr($serverName, strrpos($serverName, ':') + 1);

    // Server expects exactly 3 requests to reach the wire:
    // 1) stripped draft POST, 2) clean draft POST, 3) non-draft_only /sign POST.
    // The 3 blocked signing requests MUST NEVER connect to the server.
    $expectedWireRequests = 3;
    $pid = function_exists('pcntl_fork') ? pcntl_fork() : -1;
    if ($pid === 0) {
        for ($i = 0; $i < $expectedWireRequests; $i++) {
            $client = @stream_socket_accept($server, 5);
            if (! is_resource($client)) {
                break;
            }
            stream_set_timeout($client, 2);
            $raw = '';
            while (! str_contains($raw, "\r\n\r\n")) {
                $chunk = fread($client, 4096);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $raw .= $chunk;
            }
            $headerEnd = strpos($raw, "\r\n\r\n");
            $head = $headerEnd === false ? $raw : substr($raw, 0, $headerEnd);
            $body = $headerEnd === false ? '' : substr($raw, $headerEnd + 4);
            $contentLength = 0;
            if (preg_match('/^Content-Length:\s*(\d+)/im', $head, $m) === 1) {
                $contentLength = (int) $m[1];
            }
            while (strlen($body) < $contentLength) {
                $chunk = fread($client, $contentLength - strlen($body));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $body .= $chunk;
            }
            $firstLine = strtok($head, "\r\n");
            file_put_contents($logFile, json_encode([
                'request_line' => $firstLine,
                'body' => $body,
                'content_length' => $contentLength,
            ], JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
            fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: 11\r\nConnection: close\r\n\r\n{\"ok\":true}");
            fclose($client);
        }
        exit(0);
    }

    expect($pid)->toBeGreaterThan(0);

    try {
        $pdo = new PDO('sqlite::memory:');
        $connection = new SQLiteConnection($pdo, ':memory:');
        $scope = new ConnectionScope($connection, new DatabaseTransactionsManager);
        $sealer = new WireSealer($scope, str_repeat('d', 32));

        $gostRegistry = new GostMtlsProfileRegistry;
        $gostRegistry->register(
            tenantId: 'tenant-100',
            gatewayId: 'gw-gost-draft',
            clientCertRef: 'vault://certs/tenant-100/gw-gost-draft.pem',
            clientKeyRef: 'vault://keys/tenant-100/gw-gost-draft.key',
            caBundleRef: 'vault://ca/national-root-ca.pem',
            draftOnly: true,
        );

        $transport = new PhysicalHttpTransport(
            scope: $scope,
            sealer: $sealer,
            draftOnlyProfiles: $compiledOptions->egress->draftOnlyProfiles,
            gostProfiles: $gostRegistry,
        );

        // A. Signing URI blocked via `draftOnlyProfiles` binding BEFORE touching socket.
        $capSign = buildAuthorizedHttpCapability(
            $scope,
            $sealer,
            $port,
            'POST',
            '/v1/payments/123/sign?urgent=1',
            '{"amount":"100.00"}',
            routeKey: 'bank-openapi-draft',
        );
        $resSign = $transport->sendOnce($capSign);
        expect($resSign->wasDelivered())->toBeTrue()
            ->and($resSign->wireBytes)->toBe(0)
            ->and($resSign->response?->statusCode)->toBe(403)
            ->and($resSign->response?->header('x-proxyma-error-code'))->toBe('PXM_SIGNING_FORBIDDEN')
            ->and($resSign->response?->body->bytes())->toContain('PXM_SIGNING_FORBIDDEN')
            ->and($capSign->isConsumed())->toBeTrue();

        // B. Execution URI blocked via `GostMtlsProfileRegistry` `draft_only = true` binding.
        $capConfirm = buildAuthorizedHttpCapability(
            $scope,
            $sealer,
            $port,
            'POST',
            '/v2/orders/987/confirm/',
            '{"confirm":true}',
            routeKey: 'gw-gost-draft',
        );
        $resConfirm = $transport->sendOnce($capConfirm);
        expect($resConfirm->response?->statusCode)->toBe(403)
            ->and($resConfirm->response?->header('x-proxyma-error-code'))->toBe('PXM_SIGNING_FORBIDDEN')
            ->and($resConfirm->wireBytes)->toBe(0);

        // C. Submit-signed URI blocked via `WireRequest(draftOnly: true)` binding.
        $capSubmit = buildAuthorizedHttpCapability(
            $scope,
            $sealer,
            $port,
            'POST',
            '/api/v1/submit-signed',
            '{"signed":true}',
            routeKey: 'unlisted-route',
            draftOnly: true,
        );
        $resSubmit = $transport->sendOnce($capSubmit);
        expect($resSubmit->response?->statusCode)->toBe(403)
            ->and($resSubmit->response?->header('x-proxyma-error-code'))->toBe('PXM_SIGNING_FORBIDDEN')
            ->and($resSubmit->wireBytes)->toBe(0);

        // D. Draft POST with signature fields has signature/OTP fields stripped BEFORE wire transmission,
        // preserving `{}` and 64-bit integers and updating Content-Length.
        $dirtyDraft = '{"paymentId":"draft-77","meta":{},"seq":9007199254740993,"digestSignatures":["MII..."],"cmsSignature":"CMS","detachedSignature":"DET","otpCode":"123456"}';
        $capDirty = buildAuthorizedHttpCapability(
            $scope,
            $sealer,
            $port,
            'POST',
            '/v1/payment-drafts',
            $dirtyDraft,
            routeKey: 'bank-openapi-draft',
            headers: [
                'Content-Type' => 'application/json',
            ],
        );
        $resDirty = $transport->sendOnce($capDirty);
        expect($resDirty->failure)->toBeNull()
            ->and($resDirty->response?->statusCode)->toBe(200);

        // E. Clean draft POST reaches the wire byte-for-byte identical.
        $cleanDraft = '{ "paymentId": "draft-78", "meta": {}, "bigId": 18446744073709551615 }';
        $capClean = buildAuthorizedHttpCapability(
            $scope,
            $sealer,
            $port,
            'POST',
            '/v1/payment-drafts',
            $cleanDraft,
            routeKey: 'bank-openapi-draft',
        );
        $resClean = $transport->sendOnce($capClean);
        expect($resClean->failure)->toBeNull()
            ->and($resClean->response?->statusCode)->toBe(200);

        // F. Non-draft_only profile passes through normally.
        $capNonDraft = buildAuthorizedHttpCapability(
            $scope,
            $sealer,
            $port,
            'POST',
            '/v1/payments/123/sign',
            '{"allowed":true}',
            routeKey: 'standard-non-draft-route',
            draftOnly: false,
        );
        $resNonDraft = $transport->sendOnce($capNonDraft);
        expect($resNonDraft->failure)->toBeNull()
            ->and($resNonDraft->response?->statusCode)->toBe(200);

        pcntl_waitpid($pid, $status);

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($logFile))));
        expect($lines)->toHaveCount(3);

        $wireRequests = array_map(static fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), $lines);

        // Request 1: dirty draft arrived stripped with `{}` and large integer intact.
        expect($wireRequests[0]['request_line'])->toBe('POST /v1/payment-drafts HTTP/1.1')
            ->and($wireRequests[0]['body'])->toBe('{"paymentId":"draft-77","meta":{},"seq":9007199254740993}')
            ->and($wireRequests[0]['content_length'])->toBe(strlen('{"paymentId":"draft-77","meta":{},"seq":9007199254740993}'));

        // Request 2: clean draft arrived byte-for-byte identical.
        expect($wireRequests[1]['request_line'])->toBe('POST /v1/payment-drafts HTTP/1.1')
            ->and($wireRequests[1]['body'])->toBe($cleanDraft);

        // Request 3: non-draft_only profile passed through to /sign.
        expect($wireRequests[2]['request_line'])->toBe('POST /v1/payments/123/sign HTTP/1.1')
            ->and($wireRequests[2]['body'])->toBe('{"allowed":true}');
    } finally {
        @fclose($server);
        cleanupTempDirRecursive($tmpDir);
    }
});

it('verifies RS256, standard EC JWK ES256, and real cryptographic GOST R 34.10-2012-256 JWS webhooks and enforces cross-process replay protection', function (): void {
    $now = new DateTimeImmutable('2026-12-05T12:00:00Z');
    $replayDir = sys_get_temp_dir().'/proxyma-replay-test-'.bin2hex(random_bytes(6));
    $replayStore = new FileWebhookReplayStore($replayDir);

    try {
        // 1. Verify official RFC 6986 Streebog-256 test vectors (M1 and M2).
        $m1 = '012345678901234567890123456789012345678901234567890123456789012';
        expect(bin2hex(Gost34102012Verifier::streebog256($m1)))
            ->toBe('9d151eefd8590b89daa6ba6cb74af9275dd051026bb149a452fd84e5e57b5500');

        $m2 = (string) hex2bin('d1e520e2e5f2f0e82c20d1f2f0e8e1eee6e820e2edf3f6e82c20e2e5fef2fa20f120eceef0ff20f1f2f0e5ebe0ece820ede020f5f0e0e1f0fbff20efebfaeafb20c8e3eef0e5e2fb');
        expect(bin2hex(Gost34102012Verifier::streebog256($m2)))
            ->toBe('9dd2fe4e90409e5da87f53976d7405b0c0cac628fc669a741d50063c557e8f50');

        // 2. Verify official RFC 7091 Section 7.1 GOST R 34.10-2012-256 test vector.
        $rfc7091Private = (string) hex2bin('7A929ADE789BB9BE10ED359DD39A72C11B60961F49397EEE1D19CE9891EC3B28');
        $rfc7091Nonce = (string) hex2bin('77105C9B20BCD3122823C8CF6FCC7B956DE33814E95B7FE64FED924594DCEAB3');
        $rfc7091DigestWire = strrev((string) hex2bin('2DFBC1B372D89A1188C09C52E0EEC61FCE52032AB1022E8E67ECE6672B043EE5'));
        $rfc7091Pub = Gost34102012Verifier::derivePublicKey($rfc7091Private, Gost34102012Verifier::CURVE_RFC7091_TEST);
        $rfc7091Sig = Gost34102012Verifier::signDigest($rfc7091DigestWire, $rfc7091Private, Gost34102012Verifier::CURVE_RFC7091_TEST, $rfc7091Nonce);
        expect(strtoupper(bin2hex($rfc7091Sig)))
            ->toBe('41AA28D2F1AB148280CD9ED56FEDA41974053554A42767B83AD043FD39DC049301456C64BA4642A1653C235A98A60249BCD6D3F746B631DF928014F6C5BF9C40')
            ->and(Gost34102012Verifier::verifyDigest($rfc7091DigestWire, $rfc7091Sig, $rfc7091Pub['x'], $rfc7091Pub['y'], Gost34102012Verifier::CURVE_RFC7091_TEST))
            ->toBeTrue();

        // 3. Real ephemeral RSA-2048 JWK (RS256).
        $rsa = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        expect($rsa)->not->toBeFalse();
        $rsaDetails = openssl_pkey_get_details($rsa);
        expect($rsaDetails)->toBeArray();
        $rs256Jwk = [
            'kty' => 'RSA',
            'kid' => 'bank-rs256-k1',
            'n' => PxmWebhookVerifier::base64UrlEncode($rsaDetails['rsa']['n']),
            'e' => PxmWebhookVerifier::base64UrlEncode($rsaDetails['rsa']['e']),
        ];

        // 4. Real ephemeral EC P-256 JWK (ES256) with standard {kty, crv, x, y} (NO PEM field).
        $ec = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        expect($ec)->not->toBeFalse();
        $ecDetails = openssl_pkey_get_details($ec);
        expect($ecDetails)->toBeArray();
        $es256Jwk = [
            'kty' => 'EC',
            'crv' => 'P-256',
            'kid' => 'bank-es256-k1',
            'x' => PxmWebhookVerifier::base64UrlEncode(str_pad($ecDetails['ec']['x'], 32, "\x00", STR_PAD_LEFT)),
            'y' => PxmWebhookVerifier::base64UrlEncode(str_pad($ecDetails['ec']['y'], 32, "\x00", STR_PAD_LEFT)),
        ];

        // 5. Real cryptographic GOST R 34.10-2012-256 keypair on CryptoPro-A (`id-tc26-gost-3410-2012-256-paramSetB`).
        $gostPrivateKey = (string) hex2bin('3B4F5A6E7D8C9B0A1F2E3D4C5B6A79887766554433221100AABBCCDDEEFF0123');
        $gostPublic = Gost34102012Verifier::derivePublicKey($gostPrivateKey, Gost34102012Verifier::CURVE_CRYPTOPRO_A);
        $gostJwk = [
            'kty' => 'GOST',
            'crv' => Gost34102012Verifier::CURVE_CRYPTOPRO_A,
            'kid' => 'gost-k1',
            'x' => PxmWebhookVerifier::base64UrlEncode($gostPublic['x']),
            'y' => PxmWebhookVerifier::base64UrlEncode($gostPublic['y']),
        ];

        // Instantiate verifier WITHOUT any custom GOST callback — uses built-in cryptographic verification!
        $verifier = new PxmWebhookVerifier(
            maxClockSkewSeconds: 300,
            jtiRetentionSeconds: 900,
            replayStore: $replayStore,
        );
        $verifier->cacheJwks('bank-rs', [$rs256Jwk], ttlSeconds: 600, nowUtc: $now);
        $verifier->cacheJwks('bank-es', [$es256Jwk], ttlSeconds: 600, nowUtc: $now);
        $verifier->cacheJwks('bank-gost', [$gostJwk], ttlSeconds: 600, nowUtc: $now);

        // --- RS256 verification ---
        $rsHeader = PxmWebhookVerifier::base64UrlEncode(json_encode(['alg' => 'RS256', 'kid' => 'bank-rs256-k1', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $rsPayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => 'evt-rs-001', 'iat' => $now->getTimestamp(), 'event' => 'statement.ready'], JSON_THROW_ON_ERROR));
        $rsSig = '';
        expect(openssl_sign($rsHeader.'.'.$rsPayload, $rsSig, $rsa, OPENSSL_ALGO_SHA256))->toBeTrue();
        $validRsJws = $rsHeader.'.'.$rsPayload.'.'.PxmWebhookVerifier::base64UrlEncode($rsSig);

        // Tampered signature MUST fail with 401 and MUST NOT poison `evt-rs-001` in replay store.
        $badRsSig = $rsSig;
        $badRsSig[0] = chr(ord($badRsSig[0]) ^ 0xFF);
        $failRs = $verifier->verify($rsHeader.'.'.$rsPayload.'.'.PxmWebhookVerifier::base64UrlEncode($badRsSig), 'bank-rs', $now);
        expect($failRs['verified'])->toBeFalse()
            ->and($failRs['status'])->toBe(401)
            ->and($failRs['error_code'])->toBe('PXM_WEBHOOK_INVALID_SIGNATURE');

        $okRs = $verifier->verify($validRsJws, 'bank-rs', $now);
        expect($okRs['verified'])->toBeTrue()
            ->and($okRs['status'])->toBe(200)
            ->and($okRs['jti'])->toBe('evt-rs-001');

        // Replay in a SECOND independent PxmWebhookVerifier instance sharing the persistent store MUST fail with 401.
        $secondVerifier = new PxmWebhookVerifier(
            maxClockSkewSeconds: 300,
            jtiRetentionSeconds: 900,
            replayStore: new FileWebhookReplayStore($replayDir),
        );
        $secondVerifier->cacheJwks('bank-rs', [$rs256Jwk], ttlSeconds: 600, nowUtc: $now);
        $replaySecondInstance = $secondVerifier->verify($validRsJws, 'bank-rs', $now);
        expect($replaySecondInstance['verified'])->toBeFalse()
            ->and($replaySecondInstance['status'])->toBe(401)
            ->and($replaySecondInstance['error_code'])->toBe('PXM_WEBHOOK_REPLAY_DETECTED');

        // Replay in a SEPARATE PHP SUBPROCESS sharing the persistent store MUST also fail with 401.
        $autoloadPath = dirname(__DIR__, 4).'/vendor/autoload.php';
        $childScript = sprintf(
            'require %s; $store = new %s(%s); $v = new %s(300, 900, null, $store); $v->cacheJwks("bank-rs", [%s], 600, new DateTimeImmutable(%s)); $r = $v->verify(%s, "bank-rs", new DateTimeImmutable(%s)); echo json_encode($r, JSON_THROW_ON_ERROR);',
            var_export($autoloadPath, true),
            FileWebhookReplayStore::class,
            var_export($replayDir, true),
            PxmWebhookVerifier::class,
            var_export($rs256Jwk, true),
            var_export($now->format(DATE_ATOM), true),
            var_export($validRsJws, true),
            var_export($now->format(DATE_ATOM), true),
        );
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open([PHP_BINARY, '-r', $childScript], $descriptors, $pipes);
        expect(is_resource($proc))->toBeTrue();
        fclose($pipes[0]);
        $childStdout = (string) stream_get_contents($pipes[1]);
        $childStderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);
        expect($exitCode)->toBe(0, $childStderr);
        $childResult = json_decode($childStdout, true, flags: JSON_THROW_ON_ERROR);
        expect($childResult['verified'])->toBeFalse()
            ->and($childResult['status'])->toBe(401)
            ->and($childResult['error_code'])->toBe('PXM_WEBHOOK_REPLAY_DETECTED');

        // --- ES256 standard EC JWK verification ---
        $esHeader = PxmWebhookVerifier::base64UrlEncode(json_encode(['alg' => 'ES256', 'kid' => 'bank-es256-k1', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $esPayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => 'evt-es-001', 'iat' => $now->getTimestamp(), 'event' => 'payment.settled'], JSON_THROW_ON_ERROR));
        $esDerSig = '';
        expect(openssl_sign($esHeader.'.'.$esPayload, $esDerSig, $ec, OPENSSL_ALGO_SHA256))->toBeTrue();
        $esRawSig = derToRawEcdsaP256($esDerSig);
        expect(strlen($esRawSig))->toBe(64);
        $validEsJws = $esHeader.'.'.$esPayload.'.'.PxmWebhookVerifier::base64UrlEncode($esRawSig);

        $okEs = $verifier->verify($validEsJws, 'bank-es', $now);
        expect($okEs['verified'])->toBeTrue()
            ->and($okEs['status'])->toBe(200)
            ->and($okEs['alg'])->toBe('ES256')
            ->and($okEs['jti'])->toBe('evt-es-001');

        $badEsRaw = $esRawSig;
        $badEsRaw[63] = chr(ord($badEsRaw[63]) ^ 0x01);
        $tamperedEsPayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => 'evt-es-002', 'iat' => $now->getTimestamp()], JSON_THROW_ON_ERROR));
        $failEs = $verifier->verify($esHeader.'.'.$tamperedEsPayload.'.'.PxmWebhookVerifier::base64UrlEncode($badEsRaw), 'bank-es', $now);
        expect($failEs['verified'])->toBeFalse()
            ->and($failEs['status'])->toBe(401)
            ->and($failEs['error_code'])->toBe('PXM_WEBHOOK_INVALID_SIGNATURE');

        // --- Real cryptographic GOST R 34.10-2012-256 verification (both `gost34.10-2012` and `GOSTR3410_2012_256`) ---
        foreach (PxmWebhookVerifier::GOST_ALGORITHMS as $index => $gostAlg) {
            $gostHeader = PxmWebhookVerifier::base64UrlEncode(json_encode(['alg' => $gostAlg, 'kid' => 'gost-k1'], JSON_THROW_ON_ERROR));
            $gostPayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => "evt-gost-00{$index}", 'iat' => $now->getTimestamp(), 'tx' => "op-7{$index}"], JSON_THROW_ON_ERROR));
            $gostRawSig = Gost34102012Verifier::sign($gostHeader.'.'.$gostPayload, $gostPrivateKey, Gost34102012Verifier::CURVE_CRYPTOPRO_A);
            $validGostJws = $gostHeader.'.'.$gostPayload.'.'.PxmWebhookVerifier::base64UrlEncode($gostRawSig);

            $okGost = $verifier->verify($validGostJws, 'bank-gost', $now);
            expect($okGost['verified'])->toBeTrue()
                ->and($okGost['status'])->toBe(200)
                ->and($okGost['alg'])->toBe($gostAlg);

            // Tampered signature MUST fail with 401.
            $badGostSig = $gostRawSig;
            $badGostSig[10] = chr(ord($badGostSig[10]) ^ 0xFF);
            $badGostPayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => "evt-gost-bad-{$index}", 'iat' => $now->getTimestamp()], JSON_THROW_ON_ERROR));
            $failGost = $verifier->verify($gostHeader.'.'.$badGostPayload.'.'.PxmWebhookVerifier::base64UrlEncode($badGostSig), 'bank-gost', $now);
            expect($failGost['verified'])->toBeFalse()
                ->and($failGost['status'])->toBe(401)
                ->and($failGost['error_code'])->toBe('PXM_WEBHOOK_INVALID_SIGNATURE');
        }

        // Expired timestamp (> 300s skew) MUST fail with 401.
        $gostHeader = PxmWebhookVerifier::base64UrlEncode(json_encode(['alg' => 'gost34.10-2012', 'kid' => 'gost-k1'], JSON_THROW_ON_ERROR));
        $stalePayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => 'evt-stale-001', 'iat' => $now->getTimestamp() - 900], JSON_THROW_ON_ERROR));
        $staleSig = Gost34102012Verifier::sign($gostHeader.'.'.$stalePayload, $gostPrivateKey, Gost34102012Verifier::CURVE_CRYPTOPRO_A);
        $failStale = $verifier->verify($gostHeader.'.'.$stalePayload.'.'.PxmWebhookVerifier::base64UrlEncode($staleSig), 'bank-gost', $now);
        expect($failStale['verified'])->toBeFalse()
            ->and($failStale['status'])->toBe(401)
            ->and($failStale['error_code'])->toBe('PXM_WEBHOOK_TIMESTAMP_EXPIRED');

        // Pruning expired replay entries cleans up the store directory.
        expect($replayStore->pruneExpired($now->getTimestamp() + 1000))->toBeGreaterThanOrEqual(4);
    } finally {
        cleanupTempDirRecursive($replayDir);
    }
});

it('isolates GOST TLS 1.2 / 1.3 mTLS client certificates strictly per tenant and gateway and binds draft_only', function (): void {
    $registry = new GostMtlsProfileRegistry;
    $registry->register(
        tenantId: 'tenant-100',
        gatewayId: 'gw-bank-a',
        clientCertRef: 'vault://certs/tenant-100/gw-bank-a.pem',
        clientKeyRef: 'vault://keys/tenant-100/gw-bank-a.key',
        caBundleRef: 'vault://ca/national-root-ca.pem',
        tlsVersion: GostMtlsProfileRegistry::TLS_1_3,
        cipherSuites: [
            GostMtlsProfileRegistry::CIPHER_GOST_2012_KUZNYECHIK,
            GostMtlsProfileRegistry::CIPHER_GOST_2012_TLS12,
        ],
        draftOnly: true,
    );

    $opts = $registry->transportOptions('tenant-100', 'gw-bank-a');
    expect($opts['ssl_version'])->toBe('TLSv1.3')
        ->and($opts['cipher_list'])->toBe('TLS_GOSTR341112_256_WITH_KUZNYECHIK_CTR_OMAC:GOST2012-GOST8912-GOST8912')
        ->and($opts['verify_peer'])->toBeTrue()
        ->and($opts['client_cert_ref'])->toBe('vault://certs/tenant-100/gw-bank-a.pem')
        ->and($opts['draft_only'])->toBeTrue()
        ->and($registry->isDraftOnly('tenant-100', 'gw-bank-a'))->toBeTrue()
        ->and($registry->isDraftOnly('tenant-200', 'gw-bank-a'))->toBeFalse();

    // Cross-tenant lookup MUST fail closed (isolated per tenant/gateway).
    expect(fn () => $registry->resolveForTenant('tenant-200', 'gw-bank-a'))
        ->toThrow(RuntimeException::class);

    // Weak non-GOST cipher MUST be rejected.
    expect(fn () => $registry->register(
        'tenant-100',
        'gw-weak',
        'cert',
        'key',
        'ca',
        GostMtlsProfileRegistry::TLS_1_2,
        ['RC4-SHA'],
    ))->toThrow(InvalidArgumentException::class);
});

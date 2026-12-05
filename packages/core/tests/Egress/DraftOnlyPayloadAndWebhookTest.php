<?php

declare(strict_types=1);

use Proxyma\Domain\Catalog\RouteProfile;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Egress\Guards\DraftOnlyPayloadGuard;
use Proxyma\Tls\GostMtlsProfileRegistry;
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

it('preserves clean JSON byte-for-byte, strips signature fields safely, and fails closed on invalid or over-depth JSON', function (): void {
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

    // 3. R2 Finding #7: Syntactically valid JSON nested deeper than PHP's json_validate() limit (512)
    // carrying a hidden `cmsSignature` MUST fail closed (allowed = false, status = 403, body = null),
    // never returning allowed = true with unstripped raw bytes!
    $deepNestedJson = str_repeat('{"a":', 520).'{"cmsSignature":"MIAGCSqGSIb3DQEHAqCAMIACAQExDzAN"}'.str_repeat('}', 520);
    expect(json_validate($deepNestedJson))->toBeFalse();
    $deepDecision = $guard->guard('POST', '/v1/payment-drafts', $deepNestedJson, draftOnly: true, contentType: 'application/json');
    expect($deepDecision['allowed'])->toBeFalse()
        ->and($deepDecision['status'])->toBe(403)
        ->and($deepDecision['error_code'])->toBe(DraftOnlyPayloadGuard::ERROR_CODE_INVALID_JSON)
        ->and($deepDecision['body'])->toBeNull();
    expect(fn () => $guard->assertAllowedAndSanitize('POST', '/v1/payment-drafts', $deepNestedJson, draftOnly: true))
        ->toThrow(RuntimeException::class, DraftOnlyPayloadGuard::ERROR_CODE_INVALID_JSON);

    // 4. R2 Finding #7: Malformed JSON carrying signature fields MUST also fail closed with 403.
    $malformedJson = '{"paymentId":"pay-bad","digestSignatures":["MII..."],}';
    $malformedDecision = $guard->guard('POST', '/v1/payment-drafts', $malformedJson, draftOnly: true);
    expect($malformedDecision['allowed'])->toBeFalse()
        ->and($malformedDecision['status'])->toBe(403)
        ->and($malformedDecision['error_code'])->toBe(DraftOnlyPayloadGuard::ERROR_CODE_INVALID_JSON)
        ->and($malformedDecision['body'])->toBeNull();

    // 5. Spoofed non-JSON Content-Type smuggling JSON or forbidden fields MUST also fail closed.
    $spoofedDecision = $guard->guard('POST', '/v1/payment-drafts', $deepNestedJson, draftOnly: true, contentType: 'text/plain');
    expect($spoofedDecision['allowed'])->toBeFalse()
        ->and($spoofedDecision['status'])->toBe(403);
    $formSmuggle = $guard->guard('POST', '/v1/payment-drafts', 'amount=100&cmsSignature=MII...', draftOnly: true, contentType: 'application/x-www-form-urlencoded');
    expect($formSmuggle['allowed'])->toBeFalse()
        ->and($formSmuggle['status'])->toBe(403)
        ->and($formSmuggle['error_code'])->toBe(DraftOnlyPayloadGuard::ERROR_CODE_SIGNING_FORBIDDEN);
});

it('matches draft_only_profiles against RouteProfile::profileKey even when route and host have distinct keys', function (): void {
    $gostRegistry = new GostMtlsProfileRegistry;
    $gostRegistry->register(
        tenantId: 'tenant-100',
        gatewayId: 'gw-gost-draft',
        clientCertRef: 'vault://certs/tenant-100/gw-gost-draft.pem',
        clientKeyRef: 'vault://keys/tenant-100/gw-gost-draft.key',
        caBundleRef: 'vault://ca/national-root-ca.pem',
        draftOnly: true,
    );

    $guard = DraftOnlyPayloadGuard::fromConfig(
        ['draft_only_profiles' => ['bank-openapi-draft', 'treasury-*']],
        $gostRegistry,
    );

    // B3 (R2): Catalog RouteProfile has profileKey = 'bank-openapi-draft', while routeKey and host
    // have completely separate keys (`route-primary-01` and `egress-node-7.internal`).
    $profile = new RouteProfile(
        id: Uuid::random(),
        tenantKey: new TenantKey('tenant-100'),
        profileKey: 'bank-openapi-draft',
        memberRouteIds: [Uuid::random()],
    );

    expect($guard->isDraftOnlyProfile(
        profileKey: $profile->profileKey,
        routeKey: 'route-primary-01',
        egressKey: 'egress-pool-a',
        host: 'egress-node-7.internal',
    ))->toBeTrue();

    // Signing endpoint MUST be blocked with 403 PXM_SIGNING_FORBIDDEN via profileKey match.
    $blocked = $guard->guardRouteProfile(
        profile: $profile,
        method: 'POST',
        uri: 'https://egress-node-7.internal/v1/payments/123/sign',
        body: '{"amount":"100.00"}',
        routeKey: 'route-primary-01',
        egressKey: 'egress-pool-a',
    );
    expect($blocked['allowed'])->toBeFalse()
        ->and($blocked['status'])->toBe(403)
        ->and($blocked['error_code'])->toBe('PXM_SIGNING_FORBIDDEN');

    // Draft endpoint MUST strip signature fields via profileKey match.
    $sanitized = $guard->guardRouteProfile(
        profile: $profile,
        method: 'POST',
        uri: 'https://egress-node-7.internal/v1/payment-drafts',
        body: '{"paymentId":"draft-77","meta":{},"digestSignatures":["MII..."],"otpCode":"123456"}',
        routeKey: 'route-primary-01',
        egressKey: 'egress-pool-a',
    );
    expect($sanitized['allowed'])->toBeTrue()
        ->and($sanitized['body'])->toBe('{"paymentId":"draft-77","meta":{}}')
        ->and($sanitized['stripped_fields'])->toBe(['digestSignatures', 'otpCode']);

    // Wildcard prefix pattern `treasury-*` matches profileKey.
    $wildcardDecision = $guard->guardForProfile(
        method: 'POST',
        uri: '/api/execute-payment',
        body: '{"amount":"50"}',
        profileKey: 'treasury-bank-v2',
        routeKey: 'other-route',
    );
    expect($wildcardDecision['allowed'])->toBeFalse()
        ->and($wildcardDecision['status'])->toBe(403);

    // GOST mTLS registry `draft_only = true` matches for the owning tenant only.
    $gostDecision = $guard->guardForProfile(
        method: 'POST',
        uri: '/v2/orders/987/confirm',
        body: '{"confirm":true}',
        routeKey: 'gw-gost-draft',
        tenantId: 'tenant-100',
    );
    expect($gostDecision['allowed'])->toBeFalse()
        ->and($gostDecision['status'])->toBe(403);

    // Unlisted non-draft profile passes through cleanly.
    $nonDraftProfile = new RouteProfile(
        id: Uuid::random(),
        tenantKey: new TenantKey('tenant-100'),
        profileKey: 'public-rates-feed',
        memberRouteIds: [Uuid::random()],
    );
    $allowed = $guard->guardRouteProfile(
        profile: $nonDraftProfile,
        method: 'POST',
        uri: '/v1/payments/123/sign',
        body: '{"allowed":true}',
    );
    expect($allowed['allowed'])->toBeTrue()
        ->and($allowed['body'])->toBe('{"allowed":true}');
});

it('enforces replay retention strictly exceeding 2x clock skew, race-safe locked pruning, and RS256/ES256/GOST JWS verification', function (): void {
    $now = new DateTimeImmutable('2026-12-05T12:00:00Z');
    $replayDir = sys_get_temp_dir().'/proxyma-replay-test-'.bin2hex(random_bytes(6));

    // M10 (R2): Reject jtiRetentionSeconds <= 2 * maxClockSkewSeconds so a webhook accepted at
    // `iat - skew` cannot be replayed before `iat + skew` expires.
    expect(fn () => new PxmWebhookVerifier(maxClockSkewSeconds: 300, jtiRetentionSeconds: 300, replayDirectory: $replayDir))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => new PxmWebhookVerifier(maxClockSkewSeconds: 300, jtiRetentionSeconds: 600, replayDirectory: $replayDir))
        ->toThrow(InvalidArgumentException::class);

    try {
        // 1. Verify official RFC 6986 Streebog-256 test vectors (M1 and M2).
        $m1 = '012345678901234567890123456789012345678901234567890123456789012';
        expect(bin2hex(PxmWebhookVerifier::streebog256($m1)))
            ->toBe('9d151eefd8590b89daa6ba6cb74af9275dd051026bb149a452fd84e5e57b5500');

        $m2 = (string) hex2bin('d1e520e2e5f2f0e82c20d1f2f0e8e1eee6e820e2edf3f6e82c20e2e5fef2fa20f120eceef0ff20f1f2f0e5ebe0ece820ede020f5f0e0e1f0fbff20efebfaeafb20c8e3eef0e5e2fb');
        expect(bin2hex(PxmWebhookVerifier::streebog256($m2)))
            ->toBe('9dd2fe4e90409e5da87f53976d7405b0c0cac628fc669a741d50063c557e8f50');

        // 2. Verify official RFC 7091 Section 7.1 GOST R 34.10-2012-256 test vector.
        $rfc7091Private = (string) hex2bin('7A929ADE789BB9BE10ED359DD39A72C11B60961F49397EEE1D19CE9891EC3B28');
        $rfc7091Nonce = (string) hex2bin('77105C9B20BCD3122823C8CF6FCC7B956DE33814E95B7FE64FED924594DCEAB3');
        $rfc7091DigestWire = strrev((string) hex2bin('2DFBC1B372D89A1188C09C52E0EEC61FCE52032AB1022E8E67ECE6672B043EE5'));
        $rfc7091Pub = PxmWebhookVerifier::gostDerivePublicKey($rfc7091Private, PxmWebhookVerifier::CURVE_RFC7091_TEST);
        $rfc7091Sig = PxmWebhookVerifier::gostSignDigest($rfc7091DigestWire, $rfc7091Private, PxmWebhookVerifier::CURVE_RFC7091_TEST, $rfc7091Nonce);
        expect(strtoupper(bin2hex($rfc7091Sig)))
            ->toBe('41AA28D2F1AB148280CD9ED56FEDA41974053554A42767B83AD043FD39DC049301456C64BA4642A1653C235A98A60249BCD6D3F746B631DF928014F6C5BF9C40')
            ->and(PxmWebhookVerifier::gostVerifyDigest($rfc7091DigestWire, $rfc7091Sig, $rfc7091Pub['x'], $rfc7091Pub['y'], PxmWebhookVerifier::CURVE_RFC7091_TEST))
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

        // 5. Real cryptographic GOST R 34.10-2012-256 keypair on CryptoPro-A.
        $gostPrivateKey = (string) hex2bin('3B4F5A6E7D8C9B0A1F2E3D4C5B6A79887766554433221100AABBCCDDEEFF0123');
        $gostPublic = PxmWebhookVerifier::gostDerivePublicKey($gostPrivateKey, PxmWebhookVerifier::CURVE_CRYPTOPRO_A);
        $gostJwk = [
            'kty' => 'GOST',
            'crv' => PxmWebhookVerifier::CURVE_CRYPTOPRO_A,
            'kid' => 'gost-k1',
            'x' => PxmWebhookVerifier::base64UrlEncode($gostPublic['x']),
            'y' => PxmWebhookVerifier::base64UrlEncode($gostPublic['y']),
        ];

        $verifier = new PxmWebhookVerifier(
            maxClockSkewSeconds: 300,
            jtiRetentionSeconds: 601,
            replayDirectory: $replayDir,
        );
        $verifier->cacheJwks('bank-rs', [$rs256Jwk], ttlSeconds: 1800, nowUtc: $now->modify('-300 seconds'));
        $verifier->cacheJwks('bank-es', [$es256Jwk], ttlSeconds: 1800, nowUtc: $now->modify('-300 seconds'));
        $verifier->cacheJwks('bank-gost', [$gostJwk], ttlSeconds: 1800, nowUtc: $now->modify('-300 seconds'));

        // --- M10 boundary test: delivered at earliest valid instant `iat - 300`, replayed at latest inclusive instant `iat + 300` ---
        $rsHeader = PxmWebhookVerifier::base64UrlEncode(json_encode(['alg' => 'RS256', 'kid' => 'bank-rs256-k1', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $rsPayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => 'evt-rs-window', 'iat' => $now->getTimestamp(), 'event' => 'statement.ready'], JSON_THROW_ON_ERROR));
        $rsSig = '';
        expect(openssl_sign($rsHeader.'.'.$rsPayload, $rsSig, $rsa, OPENSSL_ALGO_SHA256))->toBeTrue();
        $validRsJws = $rsHeader.'.'.$rsPayload.'.'.PxmWebhookVerifier::base64UrlEncode($rsSig);

        // Tampered signature MUST fail with 401 and MUST NOT poison `evt-rs-window` in replay store.
        $badRsSig = $rsSig;
        $badRsSig[0] = chr(ord($badRsSig[0]) ^ 0xFF);
        $failRs = $verifier->verify($rsHeader.'.'.$rsPayload.'.'.PxmWebhookVerifier::base64UrlEncode($badRsSig), 'bank-rs', $now->modify('-300 seconds'));
        expect($failRs['verified'])->toBeFalse()
            ->and($failRs['status'])->toBe(401)
            ->and($failRs['error_code'])->toBe('PXM_WEBHOOK_INVALID_SIGNATURE');

        $okEarly = $verifier->verify($validRsJws, 'bank-rs', $now->modify('-300 seconds'));
        expect($okEarly['verified'])->toBeTrue()
            ->and($okEarly['status'])->toBe(200);

        // Replay at the final inclusive timestamp `iat + 300` MUST STILL be rejected as a replay!
        $replayAtEndOfWindow = $verifier->verify($validRsJws, 'bank-rs', $now->modify('+300 seconds'));
        expect($replayAtEndOfWindow['verified'])->toBeFalse()
            ->and($replayAtEndOfWindow['status'])->toBe(401)
            ->and($replayAtEndOfWindow['error_code'])->toBe('PXM_WEBHOOK_REPLAY_DETECTED');

        // Replay in a SECOND independent PxmWebhookVerifier instance sharing the persistent directory MUST fail with 401.
        $secondVerifier = new PxmWebhookVerifier(
            maxClockSkewSeconds: 300,
            jtiRetentionSeconds: 601,
            replayDirectory: $replayDir,
        );
        $secondVerifier->cacheJwks('bank-rs', [$rs256Jwk], ttlSeconds: 1800, nowUtc: $now->modify('-300 seconds'));
        $replaySecondInstance = $secondVerifier->verify($validRsJws, 'bank-rs', $now);
        expect($replaySecondInstance['verified'])->toBeFalse()
            ->and($replaySecondInstance['status'])->toBe(401)
            ->and($replaySecondInstance['error_code'])->toBe('PXM_WEBHOOK_REPLAY_DETECTED');

        // Replay in a SEPARATE PHP SUBPROCESS sharing the replay directory MUST also fail with 401.
        $autoloadPath = dirname(__DIR__, 4).'/vendor/autoload.php';
        $childScript = sprintf(
            'require %s; $v = new %s(300, 601, null, %s); $v->cacheJwks("bank-rs", [%s], 1800, new DateTimeImmutable(%s)); $r = $v->verify(%s, "bank-rs", new DateTimeImmutable(%s)); echo json_encode($r, JSON_THROW_ON_ERROR);',
            var_export($autoloadPath, true),
            PxmWebhookVerifier::class,
            var_export($replayDir, true),
            var_export($rs256Jwk, true),
            var_export($now->modify('-300 seconds')->format(DATE_ATOM), true),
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

        // --- Real cryptographic GOST R 34.10-2012-256 verification ---
        foreach (PxmWebhookVerifier::GOST_ALGORITHMS as $index => $gostAlg) {
            $gostHeader = PxmWebhookVerifier::base64UrlEncode(json_encode(['alg' => $gostAlg, 'kid' => 'gost-k1'], JSON_THROW_ON_ERROR));
            $gostPayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => "evt-gost-00{$index}", 'iat' => $now->getTimestamp(), 'tx' => "op-7{$index}"], JSON_THROW_ON_ERROR));
            $gostRawSig = PxmWebhookVerifier::gostSign($gostHeader.'.'.$gostPayload, $gostPrivateKey, PxmWebhookVerifier::CURVE_CRYPTOPRO_A);
            $validGostJws = $gostHeader.'.'.$gostPayload.'.'.PxmWebhookVerifier::base64UrlEncode($gostRawSig);

            $okGost = $verifier->verify($validGostJws, 'bank-gost', $now);
            expect($okGost['verified'])->toBeTrue()
                ->and($okGost['status'])->toBe(200)
                ->and($okGost['alg'])->toBe($gostAlg);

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
        $staleSig = PxmWebhookVerifier::gostSign($gostHeader.'.'.$stalePayload, $gostPrivateKey, PxmWebhookVerifier::CURVE_CRYPTOPRO_A);
        $failStale = $verifier->verify($gostHeader.'.'.$stalePayload.'.'.PxmWebhookVerifier::base64UrlEncode($staleSig), 'bank-gost', $now);
        expect($failStale['verified'])->toBeFalse()
            ->and($failStale['status'])->toBe(401)
            ->and($failStale['error_code'])->toBe('PXM_WEBHOOK_TIMESTAMP_EXPIRED');

        // R2 Finding #6: pruneExpiredReplayTokens() MUST hold LOCK_EX across unlink() and MUST NOT
        // delete a token file currently locked by a concurrent claimer.
        $tokenFiles = glob($replayDir.'/*.jti') ?: [];
        expect($tokenFiles)->not->toBeEmpty();
        $lockedFile = $tokenFiles[0];
        $lockHandle = fopen($lockedFile, 'c+b');
        expect($lockHandle)->not->toBeFalse();
        expect(flock($lockHandle, LOCK_EX))->toBeTrue();
        try {
            // Even when pruning far in the future, the exclusively locked file MUST NOT be deleted.
            $verifier->pruneExpiredReplayTokens($now->getTimestamp() + 2000);
            expect(is_file($lockedFile))->toBeTrue();
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }

        // Once unlocked and expired, pruneExpiredReplayTokens() removes the remaining expired file.
        expect($verifier->pruneExpiredReplayTokens($now->getTimestamp() + 2000))->toBe(1)
            ->and(is_file($lockedFile))->toBeFalse();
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

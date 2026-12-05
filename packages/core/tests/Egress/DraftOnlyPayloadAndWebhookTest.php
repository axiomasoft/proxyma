<?php

declare(strict_types=1);

use Proxyma\Egress\Guards\DraftOnlyPayloadGuard;
use Proxyma\Tls\GostMtlsProfileRegistry;
use Proxyma\Webhooks\PxmWebhookVerifier;

it('blocks outbound signing and direct payment execution endpoints with 403 PXM_SIGNING_FORBIDDEN', function (): void {
    $guard = new DraftOnlyPayloadGuard;

    $forbiddenUris = [
        '/v1/payments/123/sign',
        '/api/execute-payment',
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

it('recursively strips cryptographic signature and OTP container fields from outbound draft payloads', function (): void {
    $guard = new DraftOnlyPayloadGuard;

    $rawDraftJson = json_encode([
        'paymentId' => 'pay-001',
        'amountMinor' => '12200000',
        'digestSignatures' => ['MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8A'],
        'otpCode' => '654321',
        'nested' => [
            'document' => [
                'purpose' => 'Invoice #42',
                'cmsSignature' => 'MIAGCSqGSIb3DQEHAqCAMIACAQExDzAN',
                'attachments' => [
                    [
                        'name' => 'order.xml',
                        'detachedSignature' => 'MIIEowIBAAKCAQEA',
                    ],
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $result = $guard->assertAllowedAndSanitize('POST', '/v1/payment-drafts', $rawDraftJson, draftOnly: true);

    expect($result['body'])->toBeString();
    $decoded = json_decode((string) $result['body'], true, flags: JSON_THROW_ON_ERROR);

    expect($decoded)->toBe([
        'paymentId' => 'pay-001',
        'amountMinor' => '12200000',
        'nested' => [
            'document' => [
                'purpose' => 'Invoice #42',
                'attachments' => [
                    [
                        'name' => 'order.xml',
                    ],
                ],
            ],
        ],
    ])->and($result['stripped_fields'])->toContain(
        'digestSignatures',
        'otpCode',
        'nested.document.cmsSignature',
        'nested.document.attachments.0.detachedSignature',
    );
});

it('verifies RS256 and GOST 34.10-2012 JWS webhooks and rejects tampered signatures, replays, and expired timestamps with 401', function (): void {
    $now = new DateTimeImmutable('2026-12-05T12:00:00Z');

    // Generate a real ephemeral RSA-2048 keypair and export JWK (n, e).
    $rsa = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    expect($rsa)->not->toBeFalse();
    $details = openssl_pkey_get_details($rsa);
    expect($details)->toBeArray();

    $rs256Jwk = [
        'kty' => 'RSA',
        'kid' => 'bank-rs256-k1',
        'n' => PxmWebhookVerifier::base64UrlEncode($details['rsa']['n']),
        'e' => PxmWebhookVerifier::base64UrlEncode($details['rsa']['e']),
    ];

    $gostSecret = 'test-gost-verification-key-material';
    $verifier = new PxmWebhookVerifier(
        maxClockSkewSeconds: 300,
        jtiRetentionSeconds: 900,
        gostVerifier: static function (string $signingInput, string $rawSig, array $jwk, string $alg) use ($gostSecret): bool {
            if (! in_array($alg, PxmWebhookVerifier::GOST_ALGORITHMS, true)) {
                return false;
            }
            $expected = hash_hmac('sha256', $alg.'|'.($jwk['kid'] ?? '').'|'.$signingInput, $gostSecret, true);

            return hash_equals($expected, $rawSig);
        },
    );

    $verifier->cacheJwks('bank-rs', [$rs256Jwk], ttlSeconds: 600, nowUtc: $now);
    $verifier->cacheJwks('bank-gost', [['kty' => 'GOST', 'kid' => 'gost-k1']], ttlSeconds: 600, nowUtc: $now);

    // 1. Valid RS256 webhook verifies cleanly.
    $rsHeader = PxmWebhookVerifier::base64UrlEncode(json_encode(['alg' => 'RS256', 'kid' => 'bank-rs256-k1', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
    $rsPayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => 'evt-rs-001', 'iat' => $now->getTimestamp(), 'event' => 'statement.ready'], JSON_THROW_ON_ERROR));
    $rsSig = '';
    expect(openssl_sign($rsHeader.'.'.$rsPayload, $rsSig, $rsa, OPENSSL_ALGO_SHA256))->toBeTrue();
    $validRsJws = $rsHeader.'.'.$rsPayload.'.'.PxmWebhookVerifier::base64UrlEncode($rsSig);

    $okRs = $verifier->verify($validRsJws, 'bank-rs', $now);
    expect($okRs['verified'])->toBeTrue()
        ->and($okRs['status'])->toBe(200)
        ->and($okRs['jti'])->toBe('evt-rs-001');

    // Replay of the exact same jti MUST fail with 401.
    $replay = $verifier->verify($validRsJws, 'bank-rs', $now);
    expect($replay['verified'])->toBeFalse()
        ->and($replay['status'])->toBe(401)
        ->and($replay['error_code'])->toBe('PXM_WEBHOOK_REPLAY_DETECTED');

    // Tampered RS256 signature MUST fail with 401.
    $badSig = $rsSig;
    $badSig[0] = chr(ord($badSig[0]) ^ 0xFF);
    $tamperedRsPayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => 'evt-rs-002', 'iat' => $now->getTimestamp()], JSON_THROW_ON_ERROR));
    $badRsJws = $rsHeader.'.'.$tamperedRsPayload.'.'.PxmWebhookVerifier::base64UrlEncode($badSig);
    $failRs = $verifier->verify($badRsJws, 'bank-rs', $now);
    expect($failRs['verified'])->toBeFalse()
        ->and($failRs['status'])->toBe(401)
        ->and($failRs['error_code'])->toBe('PXM_WEBHOOK_INVALID_SIGNATURE');

    // 2. Valid GOST 34.10-2012 webhook verifies cleanly; tampered GOST fails with 401.
    $gostHeader = PxmWebhookVerifier::base64UrlEncode(json_encode(['alg' => 'gost34.10-2012', 'kid' => 'gost-k1'], JSON_THROW_ON_ERROR));
    $gostPayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => 'evt-gost-001', 'iat' => $now->getTimestamp(), 'tx' => 'op-77'], JSON_THROW_ON_ERROR));
    $gostRawSig = hash_hmac('sha256', 'gost34.10-2012|gost-k1|'.$gostHeader.'.'.$gostPayload, $gostSecret, true);
    $validGostJws = $gostHeader.'.'.$gostPayload.'.'.PxmWebhookVerifier::base64UrlEncode($gostRawSig);

    $okGost = $verifier->verify($validGostJws, 'bank-gost', $now);
    expect($okGost['verified'])->toBeTrue()
        ->and($okGost['alg'])->toBe('gost34.10-2012');

    $badGostPayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => 'evt-gost-002', 'iat' => $now->getTimestamp()], JSON_THROW_ON_ERROR));
    $badGostJws = $gostHeader.'.'.$badGostPayload.'.'.PxmWebhookVerifier::base64UrlEncode(str_repeat("\x00", 32));
    $failGost = $verifier->verify($badGostJws, 'bank-gost', $now);
    expect($failGost['verified'])->toBeFalse()
        ->and($failGost['status'])->toBe(401)
        ->and($failGost['error_code'])->toBe('PXM_WEBHOOK_INVALID_SIGNATURE');

    // 3. Expired timestamp (> 300s skew) MUST fail with 401.
    $stalePayload = PxmWebhookVerifier::base64UrlEncode(json_encode(['jti' => 'evt-stale-001', 'iat' => $now->getTimestamp() - 900], JSON_THROW_ON_ERROR));
    $staleSig = hash_hmac('sha256', 'gost34.10-2012|gost-k1|'.$gostHeader.'.'.$stalePayload, $gostSecret, true);
    $staleJws = $gostHeader.'.'.$stalePayload.'.'.PxmWebhookVerifier::base64UrlEncode($staleSig);

    $failStale = $verifier->verify($staleJws, 'bank-gost', $now);
    expect($failStale['verified'])->toBeFalse()
        ->and($failStale['status'])->toBe(401)
        ->and($failStale['error_code'])->toBe('PXM_WEBHOOK_TIMESTAMP_EXPIRED');
});

it('isolates GOST TLS 1.2 / 1.3 mTLS client certificates strictly per tenant and gateway', function (): void {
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
    );

    $opts = $registry->transportOptions('tenant-100', 'gw-bank-a');
    expect($opts['ssl_version'])->toBe('TLSv1.3')
        ->and($opts['cipher_list'])->toBe('TLS_GOSTR341112_256_WITH_KUZNYECHIK_CTR_OMAC:GOST2012-GOST8912-GOST8912')
        ->and($opts['verify_peer'])->toBeTrue()
        ->and($opts['client_cert_ref'])->toBe('vault://certs/tenant-100/gw-bank-a.pem');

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

<?php

declare(strict_types=1);

use Proxyma\Webhooks\PxmWebhookVerifier;

/**
 * Fail-closed branches of PxmWebhookVerifier: every malformed, unsigned, stale, replayed or
 * key-confused webhook must be refused with 401 and a stable error code, never verified.
 */
const WEBHOOK_NOW = '2026-12-05T12:00:00Z';
const WEBHOOK_EPOCH = 1_796_472_000;

function webhookReplayDir(): string
{
    return sys_get_temp_dir().'/proxyma-webhook-reject-'.bin2hex(random_bytes(6));
}

function webhookCleanup(string $directory): void
{
    foreach (glob($directory.'/*') ?: [] as $file) {
        unlink($file);
    }
    if (is_dir($directory)) {
        rmdir($directory);
    }
}

/** @return array{private: OpenSSLAsymmetricKey, jwk: array<string, string>} */
function webhookEcKey(string $kid = 'es-k1'): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    assert($key !== false);
    $details = openssl_pkey_get_details($key);
    assert(is_array($details));

    return ['private' => $key, 'jwk' => ['kty' => 'EC', 'crv' => 'P-256', 'kid' => $kid,
        'x' => PxmWebhookVerifier::base64UrlEncode(str_pad($details['ec']['x'], 32, "\x00", STR_PAD_LEFT)),
        'y' => PxmWebhookVerifier::base64UrlEncode(str_pad($details['ec']['y'], 32, "\x00", STR_PAD_LEFT))]];
}

/** @param array<string, mixed> $header @param array<string, mixed> $payload */
function webhookToken(array $header, array $payload, string $signature = 'signature'): string
{
    return PxmWebhookVerifier::base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR)).'.'
        .PxmWebhookVerifier::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR)).'.'
        .PxmWebhookVerifier::base64UrlEncode($signature);
}

/** ES256 compact JWS signed with a real P-256 key (DER signature converted to raw R || S). */
function webhookEs256(OpenSSLAsymmetricKey $private, array $payload, string $kid = 'es-k1'): string
{
    $input = PxmWebhookVerifier::base64UrlEncode(json_encode(['alg' => 'ES256', 'kid' => $kid], JSON_THROW_ON_ERROR)).'.'
        .PxmWebhookVerifier::base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
    openssl_sign($input, $der, $private, OPENSSL_ALGO_SHA256);
    $offset = 3;
    $rLength = ord($der[$offset]);
    $r = substr($der, $offset + 1, $rLength);
    $sLength = ord($der[$offset + 2 + $rLength]);
    $s = substr($der, $offset + 3 + $rLength, $sLength);
    $raw = str_pad(ltrim($r, "\x00"), 32, "\x00", STR_PAD_LEFT).str_pad(ltrim($s, "\x00"), 32, "\x00", STR_PAD_LEFT);

    return $input.'.'.PxmWebhookVerifier::base64UrlEncode($raw);
}

it('refuses malformed or unsupported tokens before touching keys', function (string $token, string $code): void {
    $directory = webhookReplayDir();
    try {
        $result = new PxmWebhookVerifier(replayDirectory: $directory)->verify($token, 'bank', new DateTimeImmutable(WEBHOOK_NOW));

        expect($result['verified'])->toBeFalse()
            ->and($result['status'])->toBe(401)
            ->and($result['error_code'])->toBe($code)
            ->and($result['payload'])->toBeNull();
    } finally {
        webhookCleanup($directory);
    }
})->with([
    'two segments' => ['a.b', 'PXM_WEBHOOK_MALFORMED_JWS'],
    'empty signature segment' => ['a.b.', 'PXM_WEBHOOK_MALFORMED_JWS'],
    'invalid base64url' => ['a*.b.c', 'PXM_WEBHOOK_INVALID_ENCODING'],
    'non-object JSON' => [PxmWebhookVerifier::base64UrlEncode('"x"').'.'.PxmWebhookVerifier::base64UrlEncode('[]').'.c2ln', 'PXM_WEBHOOK_INVALID_JSON'],
    'alg none' => [webhookToken(['alg' => 'none'], ['jti' => 'a']), 'PXM_WEBHOOK_UNSUPPORTED_ALG'],
    'alg missing' => [webhookToken(['kid' => 'k'], ['jti' => 'a']), 'PXM_WEBHOOK_UNSUPPORTED_ALG'],
    'alg HS256' => [webhookToken(['alg' => 'HS256'], ['jti' => 'a']), 'PXM_WEBHOOK_UNSUPPORTED_ALG'],
    'no cached key' => [webhookToken(['alg' => 'ES256', 'kid' => 'missing'], ['jti' => 'a']), 'PXM_WEBHOOK_KEY_UNAVAILABLE'],
]);

it('refuses tokens whose claims are stale, expired or lack a jti', function (array $payload, string $code): void {
    $directory = webhookReplayDir();
    $now = new DateTimeImmutable(WEBHOOK_NOW);
    $key = webhookEcKey();
    try {
        $verifier = new PxmWebhookVerifier(replayDirectory: $directory);
        $verifier->cacheJwks('bank', [$key['jwk']], nowUtc: $now);

        $result = $verifier->verify(webhookEs256($key['private'], $payload), 'bank', $now);

        expect($result['verified'])->toBeFalse()->and($result['error_code'])->toBe($code);
    } finally {
        webhookCleanup($directory);
    }
})->with([
    'no iat' => [['jti' => 'evt-1'], 'PXM_WEBHOOK_TIMESTAMP_EXPIRED'],
    'string iat' => [['jti' => 'evt-1', 'iat' => '1765000000'], 'PXM_WEBHOOK_TIMESTAMP_EXPIRED'],
    'iat beyond skew' => [['jti' => 'evt-1', 'iat' => WEBHOOK_EPOCH - 301], 'PXM_WEBHOOK_TIMESTAMP_EXPIRED'],
    'iat in the future' => [['jti' => 'evt-1', 'iat' => WEBHOOK_EPOCH + 301], 'PXM_WEBHOOK_TIMESTAMP_EXPIRED'],
    'expired exp' => [['jti' => 'evt-1', 'iat' => WEBHOOK_EPOCH, 'exp' => WEBHOOK_EPOCH - 1], 'PXM_WEBHOOK_TIMESTAMP_EXPIRED'],
    'non-integer exp' => [['jti' => 'evt-1', 'iat' => WEBHOOK_EPOCH, 'exp' => 'later'], 'PXM_WEBHOOK_TIMESTAMP_EXPIRED'],
    'missing jti' => [['iat' => WEBHOOK_EPOCH], 'PXM_WEBHOOK_MISSING_JTI'],
    'blank jti' => [['iat' => WEBHOOK_EPOCH, 'jti' => '  '], 'PXM_WEBHOOK_MISSING_JTI'],
]);

it('stops using a cached key set once its TTL has passed', function (): void {
    $directory = webhookReplayDir();
    $now = new DateTimeImmutable(WEBHOOK_NOW);
    $key = webhookEcKey();
    try {
        $verifier = new PxmWebhookVerifier(replayDirectory: $directory);
        $verifier->cacheJwks('bank', [$key['jwk']], ttlSeconds: 60, nowUtc: $now->modify('-61 seconds'));

        expect($verifier->verify(webhookEs256($key['private'], ['jti' => 'evt-ttl', 'iat' => $now->getTimestamp()]), 'bank', $now)['error_code'])
            ->toBe('PXM_WEBHOOK_KEY_UNAVAILABLE');
    } finally {
        webhookCleanup($directory);
    }
});

it('rejects invalid key cache input', function (string $issuer, int $ttl): void {
    expect(fn () => new PxmWebhookVerifier(replayDirectory: webhookReplayDir())->cacheJwks($issuer, [], $ttl))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'blank issuer' => ['  ', 300],
    'zero ttl' => ['bank', 0],
]);

it('rejects a negative clock skew and a blank replay directory', function (): void {
    expect(fn (): PxmWebhookVerifier => new PxmWebhookVerifier(maxClockSkewSeconds: -1))->toThrow(InvalidArgumentException::class)
        ->and(fn (): PxmWebhookVerifier => new PxmWebhookVerifier(replayDirectory: '  '))->toThrow(InvalidArgumentException::class);
});

it('refuses algorithm and key-type confusion', function (string $alg, array $jwk, string $signature): void {
    $directory = webhookReplayDir();
    $now = new DateTimeImmutable(WEBHOOK_NOW);
    try {
        $verifier = new PxmWebhookVerifier(replayDirectory: $directory);
        $verifier->cacheJwks('bank', [$jwk + ['kid' => 'k1']], nowUtc: $now);

        $result = $verifier->verify(webhookToken(['alg' => $alg, 'kid' => 'k1'], ['jti' => 'evt-'.$alg, 'iat' => $now->getTimestamp()], $signature), 'bank', $now);

        expect($result['verified'])->toBeFalse()->and($result['error_code'])->toBe('PXM_WEBHOOK_INVALID_SIGNATURE');
    } finally {
        webhookCleanup($directory);
    }
})->with(function (): array {
    $ec = webhookEcKey('k1')['jwk'];
    $ecPem = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']))['key'];
    $rsaPem = openssl_pkey_get_details(openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]))['key'];

    return [
        'RS256 header with an EC PEM' => ['RS256', ['pem' => $ecPem], str_repeat('s', 256)],
        'ES256 header with an RSA PEM' => ['ES256', ['pem' => $rsaPem], str_repeat('s', 64)],
        'RS256 header with an EC JWK' => ['RS256', $ec, str_repeat('s', 256)],
        'ES256 with a DER-length signature' => ['ES256', $ec, str_repeat('s', 70)],
        'ES256 with a zero R component' => ['ES256', $ec, str_repeat("\x00", 32).str_repeat('s', 32)],
        'ES256 JWK on another curve' => ['ES256', ['crv' => 'P-384'] + $ec, str_repeat('s', 64)],
        'ES256 JWK with short coordinates' => ['ES256', ['x' => PxmWebhookVerifier::base64UrlEncode('short')] + $ec, str_repeat('s', 64)],
        'RS256 JWK with an empty modulus' => ['RS256', ['kty' => 'RSA', 'n' => '', 'e' => 'AQAB'], str_repeat('s', 256)],
        'unparseable PEM' => ['RS256', ['pem' => "-----BEGIN PUBLIC KEY-----\nnot-a-key\n-----END PUBLIC KEY-----"], str_repeat('s', 256)],
        'GOST header with an RSA JWK type' => ['gost34.10-2012', ['kty' => 'RSA', 'x' => $ec['x'], 'y' => $ec['y']], str_repeat('s', 64)],
        'GOST header with short coordinates' => ['gost34.10-2012', ['kty' => 'GOST', 'x' => 'AA', 'y' => 'AA'], str_repeat('s', 64)],
        'GOST header without key material' => ['gost34.10-2012', ['kty' => 'GOST'], str_repeat('s', 64)],
    ];
});

it('delegates GOST signatures to a pluggable verifier and records the jti only after it accepts', function (): void {
    $directory = webhookReplayDir();
    $now = new DateTimeImmutable(WEBHOOK_NOW);
    $calls = [];
    try {
        $verifier = new PxmWebhookVerifier(gostVerifier: function (string $input, string $signature, array $jwk, string $alg) use (&$calls): bool {
            $calls[] = [$alg, $jwk['kid'] ?? null, $signature];

            return $signature === 'hsm-ok';
        }, replayDirectory: $directory);
        $verifier->cacheJwks('bank', [['kty' => 'GOST', 'kid' => 'hsm']], nowUtc: $now);
        $payload = ['jti' => 'evt-hsm', 'iat' => $now->getTimestamp()];

        $refused = $verifier->verify(webhookToken(['alg' => 'GOSTR3410_2012_256', 'kid' => 'hsm'], $payload, 'hsm-bad'), 'bank', $now);
        $accepted = $verifier->assertVerified(webhookToken(['alg' => 'GOSTR3410_2012_256', 'kid' => 'hsm'], $payload, 'hsm-ok'), 'bank', $now);

        expect($refused['error_code'])->toBe('PXM_WEBHOOK_INVALID_SIGNATURE')
            ->and($accepted)->toBe($payload)
            ->and($calls)->toBe([['GOSTR3410_2012_256', 'hsm', 'hsm-bad'], ['GOSTR3410_2012_256', 'hsm', 'hsm-ok']])
            ->and(fn (): array => $verifier->assertVerified(webhookToken(['alg' => 'GOSTR3410_2012_256', 'kid' => 'hsm'], $payload, 'hsm-ok'), 'bank', $now))
            ->toThrow(RuntimeException::class, 'PXM_WEBHOOK_REPLAY_DETECTED');
    } finally {
        webhookCleanup($directory);
    }
});

it('throws a 401 RuntimeException from assertVerified for an unverified webhook', function (): void {
    $directory = webhookReplayDir();
    try {
        new PxmWebhookVerifier(replayDirectory: $directory)->assertVerified('not-a-jws', 'bank');
        $this->fail('assertVerified accepted a malformed token.');
    } catch (RuntimeException $failure) {
        expect($failure->getCode())->toBe(401)->and($failure->getMessage())->toStartWith('PXM_WEBHOOK_MALFORMED_JWS: ');
    } finally {
        webhookCleanup($directory);
    }
});

it('prunes only expired or corrupt replay records and keeps live ones', function (): void {
    $directory = webhookReplayDir();
    $now = new DateTimeImmutable(WEBHOOK_NOW);
    $key = webhookEcKey();
    try {
        $verifier = new PxmWebhookVerifier(maxClockSkewSeconds: 10, jtiRetentionSeconds: 60, replayDirectory: $directory);
        expect($verifier->pruneExpiredReplayTokens($now->getTimestamp()))->toBe(0);

        $verifier->cacheJwks('bank', [$key['jwk']], nowUtc: $now);
        expect($verifier->verify(webhookEs256($key['private'], ['jti' => 'evt-live', 'iat' => $now->getTimestamp()]), 'bank', $now)['verified'])->toBeTrue();
        file_put_contents($directory.'/corrupt.jti', 'not-a-number');
        file_put_contents($directory.'/expired.jti', (string) ($now->getTimestamp() - 1));

        expect($verifier->pruneExpiredReplayTokens($now->getTimestamp()))->toBe(2)
            ->and(glob($directory.'/*.jti'))->toHaveCount(1)
            ->and($verifier->verify(webhookEs256($key['private'], ['jti' => 'evt-live', 'iat' => $now->getTimestamp()]), 'bank', $now)['error_code'])
            ->toBe('PXM_WEBHOOK_REPLAY_DETECTED')
            ->and($verifier->pruneExpiredReplayTokens($now->getTimestamp() + 61))->toBe(1);
    } finally {
        webhookCleanup($directory);
    }
});

it('accepts a token exactly at the skew boundary so the rejection cases above are not vacuous', function (int $offset): void {
    $directory = webhookReplayDir();
    $now = new DateTimeImmutable(WEBHOOK_NOW);
    $key = webhookEcKey();
    try {
        $verifier = new PxmWebhookVerifier(replayDirectory: $directory);
        $verifier->cacheJwks('bank', [$key['jwk']], nowUtc: $now);

        expect($now->getTimestamp())->toBe(WEBHOOK_EPOCH)
            ->and($verifier->verify(webhookEs256($key['private'], ['jti' => 'evt-edge', 'iat' => WEBHOOK_EPOCH + $offset, 'exp' => WEBHOOK_EPOCH]), 'bank', $now)['verified'])
            ->toBeTrue();
    } finally {
        webhookCleanup($directory);
    }
})->with([-300, 300]);

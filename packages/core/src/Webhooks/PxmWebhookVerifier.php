<?php

declare(strict_types=1);

namespace Proxyma\Webhooks;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use RuntimeException;

/**
 * Verifier for incoming banking webhooks using RFC 7515 compact JWS signatures.
 *
 * Supports:
 * - Domestic GOST signatures (`alg: "gost34.10-2012"` and `"GOSTR3410_2012_256"`),
 * - Cacheable JWK sets for `RS256` and `ES256`,
 * - Replay protection via bounded `jti` tracking and timestamp freshness window.
 *
 * All verification failures fail closed with HTTP 401.
 */
#[Internal]
final class PxmWebhookVerifier
{
    public const int HTTP_STATUS_UNAUTHORIZED = 401;

    /** @var list<string> */
    public const array GOST_ALGORITHMS = [
        'gost34.10-2012',
        'GOSTR3410_2012_256',
    ];

    /** @var list<string> */
    public const array STANDARD_ALGORITHMS = [
        'RS256',
        'ES256',
    ];

    /**
     * Cached JWK / PEM key sets per issuer.
     *
     * @var array<string, array{expires_at: int, keys: array<string, array<string, mixed>>}>
     */
    private array $jwksCache = [];

    /**
     * Seen `jti` replay tokens mapped to their expiration UNIX timestamp.
     *
     * @var array<string, int>
     */
    private array $seenJti = [];

    /**
     * Optional pluggable GOST 34.10-2012 detached signature verifier:
     * `fn(string $signingInput, string $rawSignature, array $jwk, string $alg): bool`.
     *
     * @var (callable(string, string, array<string, mixed>, string): bool)|null
     */
    private $gostVerifier;

    /**
     * @param  (callable(string, string, array<string, mixed>, string): bool)|null  $gostVerifier
     */
    public function __construct(
        private readonly int $maxClockSkewSeconds = 300,
        private readonly int $jtiRetentionSeconds = 900,
        ?callable $gostVerifier = null,
    ) {
        if ($maxClockSkewSeconds < 0 || $jtiRetentionSeconds <= 0) {
            throw new InvalidArgumentException('Webhook verifier skew must be >= 0 and JTI retention > 0.');
        }
        $this->gostVerifier = $gostVerifier;
    }

    /**
     * Cache a JWK Set (`{"keys": [...]}`) or list of JWK/PEM entries for an issuer with a TTL.
     *
     * @param  list<array<string, mixed>>  $keys
     */
    public function cacheJwks(
        string $issuer,
        array $keys,
        int $ttlSeconds = 300,
        ?DateTimeImmutable $nowUtc = null,
    ): void {
        $issuer = trim($issuer);
        if ($issuer === '' || $ttlSeconds <= 0) {
            throw new InvalidArgumentException('JWKS cache requires a non-empty issuer and positive TTL.');
        }

        $nowEpoch = ($nowUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp();
        $indexed = [];
        foreach ($keys as $key) {
            $kid = isset($key['kid']) && is_string($key['kid']) && trim($key['kid']) !== ''
                ? trim($key['kid'])
                : '__default__';
            $indexed[$kid] = $key;
        }

        $this->jwksCache[$issuer] = [
            'expires_at' => $nowEpoch + $ttlSeconds,
            'keys' => $indexed,
        ];
    }

    /**
     * Verify a compact RFC 7515 JWS webhook token (`header.payload.signature`) fail-closed.
     *
     * @return array{
     *     verified: bool,
     *     status: int,
     *     error_code: ?string,
     *     reason: ?string,
     *     alg: ?string,
     *     kid: ?string,
     *     jti: ?string,
     *     header: ?array<string, mixed>,
     *     payload: ?array<string, mixed>
     * }
     */
    public function verify(
        string $compactJws,
        string $issuer,
        ?DateTimeImmutable $nowUtc = null,
    ): array {
        $now = ($nowUtc ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->getTimestamp();
        $this->pruneExpiredJti($now);

        $parts = explode('.', trim($compactJws));
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            return $this->unauthorized('PXM_WEBHOOK_MALFORMED_JWS', 'Compact JWS must contain 3 non-empty segments.');
        }

        $headerJson = self::base64UrlDecode($parts[0]);
        $payloadJson = self::base64UrlDecode($parts[1]);
        $rawSignature = self::base64UrlDecode($parts[2]);

        if ($headerJson === null || $payloadJson === null || $rawSignature === null || $rawSignature === '') {
            return $this->unauthorized('PXM_WEBHOOK_INVALID_ENCODING', 'Compact JWS base64url decoding failed.');
        }

        $header = json_decode($headerJson, true);
        $payload = json_decode($payloadJson, true);
        if (! is_array($header) || ! is_array($payload)) {
            return $this->unauthorized('PXM_WEBHOOK_INVALID_JSON', 'JWS header and payload must be JSON objects.');
        }

        $alg = $header['alg'] ?? null;
        if (! is_string($alg) || $alg === '' || strtolower($alg) === 'none') {
            return $this->unauthorized('PXM_WEBHOOK_UNSUPPORTED_ALG', 'Missing or forbidden JWS algorithm.');
        }

        $isGost = in_array($alg, self::GOST_ALGORITHMS, true);
        $isStandard = in_array($alg, self::STANDARD_ALGORITHMS, true);
        if (! $isGost && ! $isStandard) {
            return $this->unauthorized('PXM_WEBHOOK_UNSUPPORTED_ALG', "Unsupported JWS algorithm [$alg].");
        }

        $kid = isset($header['kid']) && is_string($header['kid']) && trim($header['kid']) !== ''
            ? trim($header['kid'])
            : '__default__';

        $key = $this->resolveCachedKey($issuer, $kid, $now);
        if ($key === null) {
            return $this->unauthorized('PXM_WEBHOOK_KEY_UNAVAILABLE', "No unexpired key [$kid] cached for issuer [$issuer].");
        }

        // Validate timestamp freshness before/alongside cryptographic verification.
        $timestampError = $this->validateTimestampClaims($payload, $now);
        if ($timestampError !== null) {
            return $this->unauthorized('PXM_WEBHOOK_TIMESTAMP_EXPIRED', $timestampError);
        }

        // Replay protection via `jti`.
        $jti = $payload['jti'] ?? null;
        if (! is_string($jti) || trim($jti) === '') {
            return $this->unauthorized('PXM_WEBHOOK_MISSING_JTI', 'Webhook payload requires a non-empty jti claim.');
        }
        $jtiKey = $issuer.':'.trim($jti);
        if (isset($this->seenJti[$jtiKey])) {
            return $this->unauthorized('PXM_WEBHOOK_REPLAY_DETECTED', 'Webhook jti has already been processed.');
        }

        $signingInput = $parts[0].'.'.$parts[1];
        $signatureOk = $isGost
            ? $this->verifyGostSignature($signingInput, $rawSignature, $key, $alg)
            : $this->verifyStandardSignature($signingInput, $rawSignature, $key, $alg);

        if (! $signatureOk) {
            return $this->unauthorized('PXM_WEBHOOK_INVALID_SIGNATURE', 'JWS cryptographic signature verification failed.');
        }

        $this->seenJti[$jtiKey] = $now + $this->jtiRetentionSeconds;

        /** @var array<string, mixed> $typedHeader */
        $typedHeader = $header;
        /** @var array<string, mixed> $typedPayload */
        $typedPayload = $payload;

        return [
            'verified' => true,
            'status' => 200,
            'error_code' => null,
            'reason' => null,
            'alg' => $alg,
            'kid' => $kid === '__default__' ? null : $kid,
            'jti' => trim($jti),
            'header' => $typedHeader,
            'payload' => $typedPayload,
        ];
    }

    /**
     * Assert that the compact JWS webhook is valid, throwing RuntimeException(code=401) otherwise.
     *
     * @return array<string, mixed> Verified payload claims.
     */
    public function assertVerified(
        string $compactJws,
        string $issuer,
        ?DateTimeImmutable $nowUtc = null,
    ): array {
        $result = $this->verify($compactJws, $issuer, $nowUtc);
        if (! $result['verified'] || $result['payload'] === null) {
            throw new RuntimeException(
                sprintf('%s: %s', $result['error_code'] ?? 'PXM_WEBHOOK_UNAUTHORIZED', $result['reason'] ?? 'Unauthorized webhook.'),
                self::HTTP_STATUS_UNAUTHORIZED,
            );
        }

        return $result['payload'];
    }

    public static function base64UrlEncode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    public static function base64UrlDecode(string $encoded): ?string
    {
        $remainder = strlen($encoded) % 4;
        if ($remainder === 1) {
            return null;
        }
        $padded = $remainder === 0 ? $encoded : $encoded.str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolveCachedKey(string $issuer, string $kid, int $nowEpoch): ?array
    {
        $entry = $this->jwksCache[$issuer] ?? null;
        if ($entry === null || $entry['expires_at'] < $nowEpoch) {
            return null;
        }

        return $entry['keys'][$kid] ?? ($kid !== '__default__' ? null : ($entry['keys']['__default__'] ?? null));
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    private function validateTimestampClaims(array $payload, int $nowEpoch): ?string
    {
        $iat = $payload['iat'] ?? ($payload['timestamp'] ?? null);
        if (! is_int($iat)) {
            return 'Webhook payload requires an integer iat or timestamp claim.';
        }

        if (abs($nowEpoch - $iat) > $this->maxClockSkewSeconds) {
            return sprintf('Webhook timestamp [%d] is outside allowed +/-%ds freshness window.', $iat, $this->maxClockSkewSeconds);
        }

        if (isset($payload['exp'])) {
            if (! is_int($payload['exp']) || $payload['exp'] < $nowEpoch) {
                return 'Webhook JWS exp claim has expired.';
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $jwk
     */
    private function verifyGostSignature(string $signingInput, string $rawSignature, array $jwk, string $alg): bool
    {
        if ($this->gostVerifier !== null) {
            return ($this->gostVerifier)($signingInput, $rawSignature, $jwk, $alg);
        }

        // OpenSSL GOST fallback if host OpenSSL ships a GOST provider/engine with PEM key.
        $pem = $jwk['pem'] ?? null;
        if (! is_string($pem) || trim($pem) === '') {
            return false;
        }

        $digestAlg = 'md_gost12_256';
        if (! in_array($digestAlg, openssl_get_md_methods(true), true)) {
            return false;
        }

        $pubKey = openssl_pkey_get_public($pem);
        if ($pubKey === false) {
            return false;
        }

        return openssl_verify($signingInput, $rawSignature, $pubKey, $digestAlg) === 1;
    }

    /**
     * @param  array<string, mixed>  $jwk
     */
    private function verifyStandardSignature(string $signingInput, string $rawSignature, array $jwk, string $alg): bool
    {
        $pem = $this->resolveStandardPublicPem($jwk, $alg);
        if ($pem === null) {
            return false;
        }

        $pubKey = openssl_pkey_get_public($pem);
        if ($pubKey === false) {
            return false;
        }

        if ($alg === 'RS256') {
            return openssl_verify($signingInput, $rawSignature, $pubKey, OPENSSL_ALGO_SHA256) === 1;
        }

        // ES256: RFC 7515 uses raw 64-byte IEEE P1363 (R || S); convert to ASN.1 DER for OpenSSL.
        if (strlen($rawSignature) === 64) {
            $der = self::ecdsaRawToDer($rawSignature);

            return openssl_verify($signingInput, $der, $pubKey, OPENSSL_ALGO_SHA256) === 1;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $jwk
     */
    private function resolveStandardPublicPem(array $jwk, string $alg): ?string
    {
        if (isset($jwk['pem']) && is_string($jwk['pem']) && trim($jwk['pem']) !== '') {
            return $jwk['pem'];
        }

        if ($alg === 'RS256' && ($jwk['kty'] ?? null) === 'RSA' && is_string($jwk['n'] ?? null) && is_string($jwk['e'] ?? null)) {
            $n = self::base64UrlDecode($jwk['n']);
            $e = self::base64UrlDecode($jwk['e']);
            if ($n === null || $e === null || $n === '' || $e === '') {
                return null;
            }

            return self::rsaModExpToPem($n, $e);
        }

        return null;
    }

    private static function rsaModExpToPem(string $modulus, string $exponent): string
    {
        $rsaPublicKey = self::asn1Sequence(
            self::asn1Integer($modulus).self::asn1Integer($exponent),
        );
        // rsaEncryption OID 1.2.840.113549.1.1.1 + NULL
        $algId = self::asn1Sequence("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
        $bitString = "\x03".self::asn1Length(strlen($rsaPublicKey) + 1)."\x00".$rsaPublicKey;
        $spki = self::asn1Sequence($algId.$bitString);

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private static function ecdsaRawToDer(string $raw64): string
    {
        $r = substr($raw64, 0, 32);
        $s = substr($raw64, 32, 32);

        return self::asn1Sequence(self::asn1Integer($r).self::asn1Integer($s));
    }

    private static function asn1Sequence(string $content): string
    {
        return "\x30".self::asn1Length(strlen($content)).$content;
    }

    private static function asn1Integer(string $unsignedBytes): string
    {
        $trimmed = ltrim($unsignedBytes, "\x00");
        if ($trimmed === '') {
            $trimmed = "\x00";
        }
        if ((ord($trimmed[0]) & 0x80) !== 0) {
            $trimmed = "\x00".$trimmed;
        }

        return "\x02".self::asn1Length(strlen($trimmed)).$trimmed;
    }

    private static function asn1Length(int $length): string
    {
        if ($length < 0x80) {
            return chr($length);
        }
        $bytes = '';
        $value = $length;
        while ($value > 0) {
            $bytes = chr($value & 0xFF).$bytes;
            $value >>= 8;
        }

        return chr(0x80 | strlen($bytes)).$bytes;
    }

    private function pruneExpiredJti(int $nowEpoch): void
    {
        foreach ($this->seenJti as $key => $expiresAt) {
            if ($expiresAt <= $nowEpoch) {
                unset($this->seenJti[$key]);
            }
        }
    }

    /**
     * @return array{
     *     verified: false,
     *     status: 401,
     *     error_code: string,
     *     reason: string,
     *     alg: null,
     *     kid: null,
     *     jti: null,
     *     header: null,
     *     payload: null
     * }
     */
    private function unauthorized(string $errorCode, string $reason): array
    {
        return [
            'verified' => false,
            'status' => self::HTTP_STATUS_UNAUTHORIZED,
            'error_code' => $errorCode,
            'reason' => $reason,
            'alg' => null,
            'kid' => null,
            'jti' => null,
            'header' => null,
            'payload' => null,
        ];
    }
}

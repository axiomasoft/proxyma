<?php

declare(strict_types=1);

namespace Proxyma\Webhooks;

use DateTimeImmutable;
use DateTimeZone;
use GMP;
use InvalidArgumentException;
use Packman\Attributes\Api;
use RuntimeException;

/**
 * Verifier for incoming banking webhooks using RFC 7515 compact JWS signatures.
 *
 * Supports:
 * - Native RFC 7091 / RFC 6986 GOST R 34.10-2012-256 + Streebog-256 signatures
 *   (`alg: "gost34.10-2012"` and `"GOSTR3410_2012_256"`), plus optional external HSM/CryptoPro callback,
 * - Cacheable standard JWK sets for `RS256` (`kty: "RSA"`) and `ES256` (`kty: "EC"`, `crv: "P-256"`),
 * - Cross-process replay protection via file-backed `flock(LOCK_EX)` token store with race-safe
 *   locked pruning and retention strictly covering the entire timestamp validity window.
 *
 * All verification failures fail closed with HTTP 401.
 */
#[Api(since: '1.0')]
final class PxmWebhookVerifier
{
    public const int HTTP_STATUS_UNAUTHORIZED = 401;

    public const string CURVE_CRYPTOPRO_A = 'id-tc26-gost-3410-2012-256-paramSetB';

    public const string CURVE_RFC7091_TEST = 'RFC7091-Test';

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

    /** @var list<int> RFC 6986 Section 6.2 nonlinear substitution S-box Pi */
    private const array STREEBOG_PI = [
        0xFC, 0xEE, 0xDD, 0x11, 0xCF, 0x6E, 0x31, 0x16, 0xFB, 0xC4, 0xFA, 0xDA, 0x23, 0xC5, 0x04, 0x4D,
        0xE9, 0x77, 0xF0, 0xDB, 0x93, 0x2E, 0x99, 0xBA, 0x17, 0x36, 0xF1, 0xBB, 0x14, 0xCD, 0x5F, 0xC1,
        0xF9, 0x18, 0x65, 0x5A, 0xE2, 0x5C, 0xEF, 0x21, 0x81, 0x1C, 0x3C, 0x42, 0x8B, 0x01, 0x8E, 0x4F,
        0x05, 0x84, 0x02, 0xAE, 0xE3, 0x6A, 0x8F, 0xA0, 0x06, 0x0B, 0xED, 0x98, 0x7F, 0xD4, 0xD3, 0x1F,
        0xEB, 0x34, 0x2C, 0x51, 0xEA, 0xC8, 0x48, 0xAB, 0xF2, 0x2A, 0x68, 0xA2, 0xFD, 0x3A, 0xCE, 0xCC,
        0xB5, 0x70, 0x0E, 0x56, 0x08, 0x0C, 0x76, 0x12, 0xBF, 0x72, 0x13, 0x47, 0x9C, 0xB7, 0x5D, 0x87,
        0x15, 0xA1, 0x96, 0x29, 0x10, 0x7B, 0x9A, 0xC7, 0xF3, 0x91, 0x78, 0x6F, 0x9D, 0x9E, 0xB2, 0xB1,
        0x32, 0x75, 0x19, 0x3D, 0xFF, 0x35, 0x8A, 0x7E, 0x6D, 0x54, 0xC6, 0x80, 0xC3, 0xBD, 0x0D, 0x57,
        0xDF, 0xF5, 0x24, 0xA9, 0x3E, 0xA8, 0x43, 0xC9, 0xD7, 0x79, 0xD6, 0xF6, 0x7C, 0x22, 0xB9, 0x03,
        0xE0, 0x0F, 0xEC, 0xDE, 0x7A, 0x94, 0xB0, 0xBC, 0xDC, 0xE8, 0x28, 0x50, 0x4E, 0x33, 0x0A, 0x4A,
        0xA7, 0x97, 0x60, 0x73, 0x1E, 0x00, 0x62, 0x44, 0x1A, 0xB8, 0x38, 0x82, 0x64, 0x9F, 0x26, 0x41,
        0xAD, 0x45, 0x46, 0x92, 0x27, 0x5E, 0x55, 0x2F, 0x8C, 0xA3, 0xA5, 0x7D, 0x69, 0xD5, 0x95, 0x3B,
        0x07, 0x58, 0xB3, 0x40, 0x86, 0xAC, 0x1D, 0xF7, 0x30, 0x37, 0x6B, 0xE4, 0x88, 0xD9, 0xE7, 0x89,
        0xE1, 0x1B, 0x83, 0x49, 0x4C, 0x3F, 0xF8, 0xFE, 0x8D, 0x53, 0xAA, 0x90, 0xCA, 0xD8, 0x85, 0x61,
        0x20, 0x71, 0x67, 0xA4, 0x2D, 0x2B, 0x09, 0x5B, 0xCB, 0x9B, 0x25, 0xD0, 0xBE, 0xE5, 0x6C, 0x52,
        0x59, 0xA6, 0x74, 0xD2, 0xE6, 0xF4, 0xB4, 0xC0, 0xD1, 0x66, 0xAF, 0xC2, 0x39, 0x4B, 0x63, 0xB6,
    ];

    /** @var list<string> RFC 6986 Section 6.4 linear transformation matrix A */
    private const array STREEBOG_MATRIX_A_HEX = [
        '8e20faa72ba0b470', '47107ddd9b505a38', 'ad08b0e0c3282d1c', 'd8045870ef14980e',
        '6c022c38f90a4c07', '3601161cf205268d', '1b8e0b0e798c13c8', '83478b07b2468764',
        'a011d380818e8f40', '5086e740ce47c920', '2843fd2067adea10', '14aff010bdd87508',
        '0ad97808d06cb404', '05e23c0468365a02', '8c711e02341b2d01', '46b60f011a83988e',
        '90dab52a387ae76f', '486dd4151c3dfdb9', '24b86a840e90f0d2', '125c354207487869',
        '092e94218d243cba', '8a174a9ec8121e5d', '4585254f64090fa0', 'accc9ca9328a8950',
        '9d4df05d5f661451', 'c0a878a0a1330aa6', '60543c50de970553', '302a1e286fc58ca7',
        '18150f14b9ec46dd', '0c84890ad27623e0', '0642ca05693b9f70', '0321658cba93c138',
        '86275df09ce8aaa8', '439da0784e745554', 'afc0503c273aa42a', 'd960281e9d1d5215',
        'e230140fc0802984', '71180a8960409a42', 'b60c05ca30204d21', '5b068c651810a89e',
        '456c34887a3805b9', 'ac361a443d1c8cd2', '561b0d22900e4669', '2b838811480723ba',
        '9bcf4486248d9f5d', 'c3e9224312c8c1a0', 'effa11af0964ee50', 'f97d86d98a327728',
        'e4fa2054a80b329c', '727d102a548b194e', '39b008152acb8227', '9258048415eb419d',
        '492c024284fbaec0', 'aa16012142f35760', '550b8e9e21f7a530', 'a48b474f9ef5dc18',
        '70a6a56e2440598e', '3853dc371220a247', '1ca76e95091051ad', '0edd37c48a08a6d8',
        '07e095624504536c', '8d70c431ac02a736', 'c83862965601dd1b', '641c314b2b8ee083',
    ];

    /** @var list<string> RFC 6986 Section 6.5 iteration constants C[1..12] */
    private const array STREEBOG_ROUND_CONSTANTS_HEX = [
        'b1085bda1ecadae9ebcb2f81c0657c1f2f6a76432e45d016714eb88d7585c4fc4b7ce09192676901a2422a08a460d31505767436cc744d23dd806559f2a64507',
        '6fa3b58aa99d2f1a4fe39d460f70b5d7f3feea720a232b9861d55e0f16b501319ab5176b12d699585cb561c2db0aa7ca55dda21bd7cbcd56e679047021b19bb7',
        'f574dcac2bce2fc70a39fc286a3d843506f15e5f529c1f8bf2ea7514b1297b7bd3e20fe490359eb1c1c93a376062db09c2b6f443867adb31991e96f50aba0ab2',
        'ef1fdfb3e81566d2f948e1a05d71e4dd488e857e335c3c7d9d721cad685e353fa9d72c82ed03d675d8b71333935203be3453eaa193e837f1220cbebc84e3d12e',
        '4bea6bacad4747999a3f410c6ca923637f151c1f1686104a359e35d7800fffbdbfcd1747253af5a3dfff00b723271a167a56a27ea9ea63f5601758fd7c6cfe57',
        'ae4faeae1d3ad3d96fa4c33b7a3039c02d66c4f95142a46c187f9ab49af08ec6cffaa6b71c9ab7b40af21f66c2bec6b6bf71c57236904f35fa68407a46647d6e',
        'f4c70e16eeaac5ec51ac86febf240954399ec6c7e6bf87c9d3473e33197a93c90992abc52d822c3706476983284a05043517454ca23c4af38886564d3a14d493',
        '9b1f5b424d93c9a703e7aa020c6e41414eb7f8719c36de1e89b4443b4ddbc49af4892bcb929b069069d18d2bd1a5c42f36acc2355951a8d9a47f0dd4bf02e71e',
        '378f5a541631229b944c9ad8ec165fde3a7d3a1b258942243cd955b7e00d0984800a440bdbb2ceb17b2b8a9aa6079c540e38dc92cb1f2a607261445183235adb',
        'abbedea680056f52382ae548b2e4f3f38941e71cff8a78db1fffe18a1b3361039fe76702af69334b7a1e6c303b7652f43698fad1153bb6c374b4c7fb98459ced',
        '7bcd9ed0efc889fb3002c6cd635afe94d8fa6bbbebab076120018021148466798a1d71efea48b9caefbacd1d7d476e98dea2594ac06fd85d6bcaa4cd81f32d1b',
        '378ee767f11631bad21380b00449b17acda43c32bcdf1d77f82012d430219f9b5d80ef9d1891cc86e71da4aa88e12852faf417d5d9b21b9948bc924af11bd720',
    ];

    /**
     * Cached JWK / PEM key sets per issuer.
     *
     * @var array<string, array{expires_at: int, keys: array<string, array<string, mixed>>}>
     */
    private array $jwksCache = [];

    private readonly string $replayDirectory;

    /**
     * Optional pluggable GOST 34.10-2012 detached signature verifier (for external HSM/CryptoPro providers):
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
        ?string $replayDirectory = null,
    ) {
        if ($maxClockSkewSeconds < 0) {
            throw new InvalidArgumentException('Webhook verifier maxClockSkewSeconds must be >= 0.');
        }

        // A webhook accepted at the earliest valid instant `now = iat - maxClockSkewSeconds`
        // remains timestamp-valid through `iat + maxClockSkewSeconds` inclusive (span `2 * skew`).
        // JTI retention MUST strictly exceed `2 * maxClockSkewSeconds` so a replay can never
        // outlive its replay record.
        $minimumRetention = (2 * $maxClockSkewSeconds) + 1;
        if ($jtiRetentionSeconds < $minimumRetention) {
            throw new InvalidArgumentException(sprintf(
                'Webhook jtiRetentionSeconds (%d) must be >= 2 * maxClockSkewSeconds + 1 (%d) to cover the full signature freshness window.',
                $jtiRetentionSeconds,
                $minimumRetention,
            ));
        }

        $resolvedDir = $replayDirectory !== null
            ? trim($replayDirectory)
            : sys_get_temp_dir().'/proxyma-webhook-replay';
        if ($resolvedDir === '') {
            throw new InvalidArgumentException('Webhook replay store directory must be non-empty.');
        }

        $this->gostVerifier = $gostVerifier;
        $this->replayDirectory = rtrim($resolvedDir, '/\\');
    }

    public function replayDirectory(): string
    {
        return $this->replayDirectory;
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

        /** @var int $iat */
        $iat = $payload['iat'] ?? $payload['timestamp'];

        // Replay protection via cross-process persistent `jti` store.
        $jti = $payload['jti'] ?? null;
        if (! is_string($jti) || trim($jti) === '') {
            return $this->unauthorized('PXM_WEBHOOK_MISSING_JTI', 'Webhook payload requires a non-empty jti claim.');
        }
        $jtiKey = $issuer.':'.trim($jti);
        if ($this->hasReplayToken($jtiKey, $now)) {
            return $this->unauthorized('PXM_WEBHOOK_REPLAY_DETECTED', 'Webhook jti has already been processed.');
        }

        $signingInput = $parts[0].'.'.$parts[1];
        $signatureOk = $isGost
            ? $this->verifyGostSignature($signingInput, $rawSignature, $key, $alg)
            : $this->verifyStandardSignature($signingInput, $rawSignature, $key, $alg);

        if (! $signatureOk) {
            return $this->unauthorized('PXM_WEBHOOK_INVALID_SIGNATURE', 'JWS cryptographic signature verification failed.');
        }

        // Record expiry strictly past both `now + jtiRetentionSeconds` and `iat + maxClockSkewSeconds`
        // (the final inclusive instant the webhook's timestamp would still be accepted).
        $expiresAtEpoch = max($now + $this->jtiRetentionSeconds, $iat + $this->maxClockSkewSeconds + 1);

        // Atomically claim the `jti` across processes after cryptographic verification succeeds.
        if (! $this->claimReplayToken($jtiKey, $now, $expiresAtEpoch)) {
            return $this->unauthorized('PXM_WEBHOOK_REPLAY_DETECTED', 'Webhook jti has already been processed.');
        }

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

    /**
     * Remove expired token files from the replay store directory without releasing the
     * exclusive file lock prior to `unlink()`, preventing a race where a concurrent
     * process re-claims the same `jti` and gets its refreshed record deleted.
     */
    public function pruneExpiredReplayTokens(int $nowEpoch): int
    {
        if (! is_dir($this->replayDirectory)) {
            return 0;
        }

        $files = glob($this->replayDirectory.'/*.jti');
        if (! is_array($files)) {
            return 0;
        }

        $removed = 0;
        foreach ($files as $file) {
            $handle = @fopen($file, 'rb');
            if ($handle === false) {
                continue;
            }

            $locked = false;
            try {
                if (! flock($handle, LOCK_EX | LOCK_NB)) {
                    continue;
                }
                $locked = true;

                // Ensure the path still points to this exact locked inode before inspecting/unlinking.
                if (! self::sameInode($handle, $file)) {
                    continue;
                }

                rewind($handle);
                $raw = stream_get_contents($handle);
                $expiry = is_string($raw) ? self::parseReplayExpiry($raw) : null;

                // Unlink WHILE STILL HOLDING LOCK_EX so no concurrent claim can refresh this file
                // between reading expiry and unlinking.
                if (($expiry === null || $expiry <= $nowEpoch) && @unlink($file)) {
                    $removed++;
                }
            } finally {
                if ($locked) {
                    flock($handle, LOCK_UN);
                }
                fclose($handle);
            }
        }

        return $removed;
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
     * Compute GOST R 34.11-2012 (Streebog-256, RFC 6986) 32-byte digest.
     */
    public static function streebog256(string $message): string
    {
        $matrixA = self::streebogMatrixABytes();
        $roundConstants = self::streebogRoundConstantBytes();

        $h = str_repeat("\x01", 64);
        $n = str_repeat("\x00", 64);
        $sigma = str_repeat("\x00", 64);

        $length = strlen($message);
        $offset = 0;
        while ($length - $offset >= 64) {
            $block = strrev(substr($message, $offset, 64));
            $h = self::streebogGN($n, $h, $block, $matrixA, $roundConstants);
            $n = self::add512Int($n, 512);
            $sigma = self::add512($sigma, $block);
            $offset += 64;
        }

        $remainder = substr($message, $offset);
        $remLength = strlen($remainder);
        $padded = str_repeat("\x00", 63 - $remLength)."\x01".strrev($remainder);
        $h = self::streebogGN($n, $h, $padded, $matrixA, $roundConstants);
        $n = self::add512Int($n, $remLength * 8);
        $sigma = self::add512($sigma, $padded);

        $zero = str_repeat("\x00", 64);
        $h = self::streebogGN($zero, $h, $n, $matrixA, $roundConstants);
        $h = self::streebogGN($zero, $h, $sigma, $matrixA, $roundConstants);

        return strrev(substr($h, 0, 32));
    }

    /**
     * Derive the 256-bit GOST R 34.10-2012 public key point `(x, y)` (32-byte big-endian each).
     *
     * @return array{x: string, y: string}
     */
    public static function gostDerivePublicKey(string $privateKeyBytes, string $curve = self::CURVE_CRYPTOPRO_A): array
    {
        self::requireGmp();
        if (strlen($privateKeyBytes) !== 32) {
            throw new InvalidArgumentException('GOST R 34.10-2012-256 private key must be 32 bytes.');
        }

        $params = self::gostCurveParams($curve);
        $d = self::bytesToGmp($privateKeyBytes);
        if (gmp_cmp($d, 0) <= 0 || gmp_cmp($d, $params['q']) >= 0) {
            throw new InvalidArgumentException('GOST private key scalar must satisfy 0 < d < q.');
        }

        $point = self::ecMul($d, [$params['xP'], $params['yP']], $params['p'], $params['a']);
        if ($point === null) {
            throw new RuntimeException('Derived GOST public key resulted in point at infinity.');
        }

        return [
            'x' => self::gmpTo32Bytes($point[0]),
            'y' => self::gmpTo32Bytes($point[1]),
        ];
    }

    /**
     * Sign `$message` with GOST R 34.10-2012-256 + Streebog-256, returning raw 64-byte `R || S`.
     */
    public static function gostSign(
        string $message,
        string $privateKeyBytes,
        string $curve = self::CURVE_CRYPTOPRO_A,
        ?string $nonceBytes = null,
    ): string {
        return self::gostSignDigest(self::streebog256($message), $privateKeyBytes, $curve, $nonceBytes);
    }

    /**
     * Sign a pre-computed 32-byte Streebog-256 digest (wire byte order; interpreted little-endian per RFC 7091 §6.1).
     */
    public static function gostSignDigest(
        string $digestBytes,
        string $privateKeyBytes,
        string $curve = self::CURVE_CRYPTOPRO_A,
        ?string $nonceBytes = null,
    ): string {
        self::requireGmp();
        if (strlen($digestBytes) !== 32 || strlen($privateKeyBytes) !== 32) {
            throw new InvalidArgumentException('GOST R 34.10-2012-256 digest and private key must each be 32 bytes.');
        }

        $params = self::gostCurveParams($curve);
        $q = $params['q'];
        $d = self::bytesToGmp($privateKeyBytes);
        if (gmp_cmp($d, 0) <= 0 || gmp_cmp($d, $q) >= 0) {
            throw new InvalidArgumentException('GOST private key scalar must satisfy 0 < d < q.');
        }

        $alpha = self::bytesToGmp(strrev($digestBytes));
        $e = gmp_mod($alpha, $q);
        if (gmp_cmp($e, 0) === 0) {
            $e = gmp_init(1);
        }

        for ($attempt = 0; $attempt < 32; $attempt++) {
            $kRaw = $nonceBytes ?? random_bytes(32);
            if (strlen($kRaw) !== 32) {
                throw new InvalidArgumentException('GOST nonce must be 32 bytes.');
            }
            $k = gmp_mod(self::bytesToGmp($kRaw), $q);
            if (gmp_cmp($k, 0) <= 0) {
                if ($nonceBytes !== null) {
                    throw new InvalidArgumentException('Provided GOST nonce is invalid modulo q.');
                }

                continue;
            }

            $c = self::ecMul($k, [$params['xP'], $params['yP']], $params['p'], $params['a']);
            if ($c === null) {
                if ($nonceBytes !== null) {
                    throw new RuntimeException('Provided GOST nonce produced point at infinity.');
                }

                continue;
            }

            $r = gmp_mod($c[0], $q);
            if (gmp_cmp($r, 0) === 0) {
                if ($nonceBytes !== null) {
                    throw new RuntimeException('Provided GOST nonce produced r = 0.');
                }

                continue;
            }

            $s = gmp_mod(gmp_add(gmp_mul($r, $d), gmp_mul($k, $e)), $q);
            if (gmp_cmp($s, 0) === 0) {
                if ($nonceBytes !== null) {
                    throw new RuntimeException('Provided GOST nonce produced s = 0.');
                }

                continue;
            }

            return self::gmpTo32Bytes($r).self::gmpTo32Bytes($s);
        }

        throw new RuntimeException('Unable to generate valid GOST R 34.10-2012-256 signature.');
    }

    /**
     * Verify a GOST R 34.10-2012-256 raw 64-byte `R || S` signature over `$message` using Streebog-256.
     */
    public static function gostVerify(
        string $message,
        string $rawSignature,
        string $publicKeyX,
        string $publicKeyY,
        string $curve = self::CURVE_CRYPTOPRO_A,
    ): bool {
        return self::gostVerifyDigest(self::streebog256($message), $rawSignature, $publicKeyX, $publicKeyY, $curve);
    }

    /**
     * Verify a GOST R 34.10-2012-256 raw 64-byte `R || S` signature against a 32-byte Streebog-256 digest.
     */
    public static function gostVerifyDigest(
        string $digestBytes,
        string $rawSignature,
        string $publicKeyX,
        string $publicKeyY,
        string $curve = self::CURVE_CRYPTOPRO_A,
    ): bool {
        if (! extension_loaded('gmp')) {
            return false;
        }

        if (strlen($digestBytes) !== 32 || strlen($rawSignature) !== 64 || strlen($publicKeyX) !== 32 || strlen($publicKeyY) !== 32) {
            return false;
        }

        try {
            $params = self::gostCurveParams($curve);
        } catch (InvalidArgumentException) {
            return false;
        }

        $p = $params['p'];
        $q = $params['q'];
        $a = $params['a'];
        $b = $params['b'];

        $r = self::bytesToGmp(substr($rawSignature, 0, 32));
        $s = self::bytesToGmp(substr($rawSignature, 32, 32));
        if (gmp_cmp($r, 0) <= 0 || gmp_cmp($r, $q) >= 0 || gmp_cmp($s, 0) <= 0 || gmp_cmp($s, $q) >= 0) {
            return false;
        }

        $xQ = self::bytesToGmp($publicKeyX);
        $yQ = self::bytesToGmp($publicKeyY);
        if (gmp_cmp($xQ, 0) < 0 || gmp_cmp($xQ, $p) >= 0 || gmp_cmp($yQ, 0) < 0 || gmp_cmp($yQ, $p) >= 0) {
            return false;
        }

        // Validate public key point Q lies on the curve: y^2 === x^3 + a*x + b (mod p).
        $lhs = gmp_mod(gmp_mul($yQ, $yQ), $p);
        $rhs = gmp_mod(gmp_add(gmp_add(gmp_powm($xQ, 3, $p), gmp_mul($a, $xQ)), $b), $p);
        if (gmp_cmp($lhs, $rhs) !== 0) {
            return false;
        }

        $alpha = self::bytesToGmp(strrev($digestBytes));
        $e = gmp_mod($alpha, $q);
        if (gmp_cmp($e, 0) === 0) {
            $e = gmp_init(1);
        }

        $v = gmp_invert($e, $q);
        if ($v === false) {
            return false;
        }

        $z1 = gmp_mod(gmp_mul($s, $v), $q);
        $z2 = gmp_mod(gmp_neg(gmp_mul($r, $v)), $q);

        $term1 = self::ecMul($z1, [$params['xP'], $params['yP']], $p, $a);
        $term2 = self::ecMul($z2, [$xQ, $yQ], $p, $a);
        $c = self::ecAdd($term1, $term2, $p, $a);
        if ($c === null) {
            return false;
        }

        $computedR = gmp_mod($c[0], $q);

        return gmp_cmp($computedR, $r) === 0;
    }

    private function claimReplayToken(string $jtiKey, int $nowEpoch, int $expiresAtEpoch): bool
    {
        $this->ensureReplayDirectory();
        $path = $this->replayTokenPath($jtiKey);

        for ($attempt = 0; $attempt < 8; $attempt++) {
            $handle = @fopen($path, 'c+b');
            if ($handle === false) {
                throw new RuntimeException(sprintf('Unable to open webhook replay store file [%s].', $path));
            }

            $locked = false;
            try {
                if (! flock($handle, LOCK_EX)) {
                    throw new RuntimeException(sprintf('Unable to acquire exclusive replay lock for [%s].', $path));
                }
                $locked = true;

                // Guard against POSIX flock+unlink race with pruneExpiredReplayTokens(): if another
                // process unlinked the file before we acquired LOCK_EX, reopen and retry.
                if (! self::sameInode($handle, $path)) {
                    continue;
                }

                rewind($handle);
                $raw = stream_get_contents($handle);
                $existingExpiry = is_string($raw) ? self::parseReplayExpiry($raw) : null;

                if ($existingExpiry !== null && $existingExpiry > $nowEpoch) {
                    return false;
                }

                rewind($handle);
                ftruncate($handle, 0);
                $written = fwrite($handle, (string) $expiresAtEpoch);
                if ($written === false) {
                    throw new RuntimeException(sprintf('Unable to persist webhook replay token to [%s].', $path));
                }
                fflush($handle);

                return true;
            } finally {
                if ($locked) {
                    flock($handle, LOCK_UN);
                }
                fclose($handle);
            }
        }

        throw new RuntimeException(sprintf('Unable to stably lock webhook replay store file [%s] after retries.', $path));
    }

    private function hasReplayToken(string $jtiKey, int $nowEpoch): bool
    {
        $path = $this->replayTokenPath($jtiKey);
        if (! is_file($path)) {
            return false;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }

        $locked = false;
        try {
            if (! flock($handle, LOCK_SH)) {
                return false;
            }
            $locked = true;

            if (! self::sameInode($handle, $path)) {
                return false;
            }

            $raw = stream_get_contents($handle);
            $existingExpiry = is_string($raw) ? self::parseReplayExpiry($raw) : null;

            return $existingExpiry !== null && $existingExpiry > $nowEpoch;
        } finally {
            if ($locked) {
                flock($handle, LOCK_UN);
            }
            fclose($handle);
        }
    }

    private function ensureReplayDirectory(): void
    {
        if (is_dir($this->replayDirectory)) {
            return;
        }

        if (! @mkdir($this->replayDirectory, 0700, true) && ! is_dir($this->replayDirectory)) {
            throw new RuntimeException(sprintf('Unable to create webhook replay store directory [%s].', $this->replayDirectory));
        }
    }

    private function replayTokenPath(string $jtiKey): string
    {
        return $this->replayDirectory.'/'.hash('sha256', $jtiKey).'.jti';
    }

    /**
     * @param  resource  $handle
     */
    private static function sameInode($handle, string $path): bool
    {
        clearstatcache(true, $path);
        $handleStat = @fstat($handle);
        $pathStat = @stat($path);
        if (! is_array($handleStat) || ! is_array($pathStat)) {
            return false;
        }

        return ($handleStat['ino'] ?? -1) === ($pathStat['ino'] ?? -2)
            && ($handleStat['dev'] ?? -1) === ($pathStat['dev'] ?? -2);
    }

    private static function parseReplayExpiry(string $raw): ?int
    {
        $trimmed = trim($raw);
        if ($trimmed === '' || ! ctype_digit($trimmed)) {
            return null;
        }

        return (int) $trimmed;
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

        if (is_string($jwk['x'] ?? null) && is_string($jwk['y'] ?? null)) {
            $kty = $jwk['kty'] ?? 'GOST';
            if ($kty !== 'GOST' && $kty !== 'EC') {
                return false;
            }
            $x = self::base64UrlDecode($jwk['x']);
            $y = self::base64UrlDecode($jwk['y']);
            if ($x === null || $y === null || strlen($x) !== 32 || strlen($y) !== 32) {
                return false;
            }
            $curve = is_string($jwk['crv'] ?? null) && trim($jwk['crv']) !== ''
                ? trim($jwk['crv'])
                : self::CURVE_CRYPTOPRO_A;

            return self::gostVerify($signingInput, $rawSignature, $x, $y, $curve);
        }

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

        $details = openssl_pkey_get_details($pubKey);
        if (! is_array($details)) {
            return false;
        }

        if ($alg === 'RS256') {
            if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
                return false;
            }

            return openssl_verify($signingInput, $rawSignature, $pubKey, OPENSSL_ALGO_SHA256) === 1;
        }

        // ES256: RFC 7515 uses raw 64-byte IEEE P1363 (R || S); convert to ASN.1 DER for OpenSSL.
        if (($details['type'] ?? null) !== OPENSSL_KEYTYPE_EC) {
            return false;
        }

        if (strlen($rawSignature) !== 64) {
            return false;
        }

        $r = substr($rawSignature, 0, 32);
        $s = substr($rawSignature, 32, 32);
        if (ltrim($r, "\x00") === '' || ltrim($s, "\x00") === '') {
            return false;
        }

        $der = self::ecdsaRawToDer($rawSignature);

        return openssl_verify($signingInput, $der, $pubKey, OPENSSL_ALGO_SHA256) === 1;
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

        if (
            $alg === 'ES256'
            && ($jwk['kty'] ?? null) === 'EC'
            && ($jwk['crv'] ?? null) === 'P-256'
            && is_string($jwk['x'] ?? null)
            && is_string($jwk['y'] ?? null)
        ) {
            $x = self::base64UrlDecode($jwk['x']);
            $y = self::base64UrlDecode($jwk['y']);
            if ($x === null || $y === null || strlen($x) !== 32 || strlen($y) !== 32) {
                return null;
            }

            return self::ecP256CoordsToPem($x, $y);
        }

        return null;
    }

    private static function rsaModExpToPem(string $modulus, string $exponent): string
    {
        $rsaPublicKey = self::asn1Sequence(
            self::asn1Integer($modulus).self::asn1Integer($exponent),
        );
        $algId = self::asn1Sequence("\x06\x09\x2a\x86\x48\x86\xf7\x0d\x01\x01\x01\x05\x00");
        $bitString = "\x03".self::asn1Length(strlen($rsaPublicKey) + 1)."\x00".$rsaPublicKey;
        $spki = self::asn1Sequence($algId.$bitString);

        return "-----BEGIN PUBLIC KEY-----\n".chunk_split(base64_encode($spki), 64, "\n")."-----END PUBLIC KEY-----\n";
    }

    private static function ecP256CoordsToPem(string $x, string $y): string
    {
        $algId = self::asn1Sequence("\x06\x07\x2a\x86\x48\xce\x3d\x02\x01\x06\x08\x2a\x86\x48\xce\x3d\x03\x01\x07");
        $uncompressedPoint = "\x04".$x.$y;
        $bitString = "\x03".self::asn1Length(strlen($uncompressedPoint) + 1)."\x00".$uncompressedPoint;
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

    /**
     * @return array{p: GMP, q: GMP, a: GMP, b: GMP, xP: GMP, yP: GMP}
     */
    private static function gostCurveParams(string $curve): array
    {
        $normalized = strtolower(trim($curve));

        return match ($normalized) {
            'id-tc26-gost-3410-2012-256-paramsetb',
            'cryptopro-a',
            'id-gostr3410-2001-cryptopro-a-paramset',
            '1.2.643.2.2.35.1',
            '1.2.643.7.1.2.1.1.2',
            'gost-2012-256-b' => [
                'p' => gmp_init('FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFD97', 16),
                'q' => gmp_init('FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFF6C611070995AD10045841B09B761B893', 16),
                'a' => gmp_init('FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFD94', 16),
                'b' => gmp_init('00000000000000000000000000000000000000000000000000000000000000A6', 16),
                'xP' => gmp_init('0000000000000000000000000000000000000000000000000000000000000001', 16),
                'yP' => gmp_init('8D91E471E0989CDA27DF505A453F2B7635294F2DDF23E3B122ACC99C9E9F1E14', 16),
            ],
            'rfc7091-test',
            'id-gostr3410-2001-testparamset' => [
                'p' => gmp_init('8000000000000000000000000000000000000000000000000000000000000431', 16),
                'q' => gmp_init('8000000000000000000000000000000150FE8A1892976154C59CFC193ACCF5B3', 16),
                'a' => gmp_init('7', 16),
                'b' => gmp_init('5FBFF498AA938CE739B8E022FBAFEF40563F6E6A3472FC2A514C0CE9DAE23B7E', 16),
                'xP' => gmp_init('2', 16),
                'yP' => gmp_init('08E2A8A0E65147D4BD6316030E16D19C85C97F0A9CA267122B96ABBCEA7E8FC8', 16),
            ],
            default => throw new InvalidArgumentException("Unsupported GOST R 34.10-2012-256 curve [$curve]."),
        };
    }

    /**
     * @param  array{0: GMP, 1: GMP}|null  $p1
     * @param  array{0: GMP, 1: GMP}|null  $p2
     * @return array{0: GMP, 1: GMP}|null
     */
    private static function ecAdd(?array $p1, ?array $p2, GMP $p, GMP $a): ?array
    {
        if ($p1 === null) {
            return $p2;
        }
        if ($p2 === null) {
            return $p1;
        }

        [$x1, $y1] = $p1;
        [$x2, $y2] = $p2;

        if (gmp_cmp($x1, $x2) === 0) {
            if (gmp_cmp(gmp_mod(gmp_add($y1, $y2), $p), 0) === 0) {
                return null;
            }
            $num = gmp_mod(gmp_add(gmp_mul(3, gmp_mul($x1, $x1)), $a), $p);
            $den = gmp_mod(gmp_mul(2, $y1), $p);
        } else {
            $num = gmp_mod(gmp_sub($y2, $y1), $p);
            $den = gmp_mod(gmp_sub($x2, $x1), $p);
        }

        $inv = gmp_invert($den, $p);
        if ($inv === false) {
            return null;
        }

        $lambda = gmp_mod(gmp_mul($num, $inv), $p);
        $x3 = gmp_mod(gmp_sub(gmp_sub(gmp_mul($lambda, $lambda), $x1), $x2), $p);
        $y3 = gmp_mod(gmp_sub(gmp_mul($lambda, gmp_sub($x1, $x3)), $y1), $p);

        return [$x3, $y3];
    }

    /**
     * @param  array{0: GMP, 1: GMP}  $point
     * @return array{0: GMP, 1: GMP}|null
     */
    private static function ecMul(GMP $scalar, array $point, GMP $p, GMP $a): ?array
    {
        $result = null;
        $addend = $point;
        $bits = gmp_strval($scalar, 2);

        for ($i = strlen($bits) - 1; $i >= 0; $i--) {
            if ($bits[$i] === '1') {
                $result = self::ecAdd($result, $addend, $p, $a);
            }
            $addend = self::ecAdd($addend, $addend, $p, $a);
            if ($addend === null) {
                break;
            }
        }

        return $result;
    }

    private static function bytesToGmp(string $bytes): GMP
    {
        return gmp_init(bin2hex($bytes), 16);
    }

    private static function gmpTo32Bytes(GMP $value): string
    {
        $hex = str_pad(gmp_strval($value, 16), 64, '0', STR_PAD_LEFT);
        $bin = hex2bin($hex);
        if ($bin === false || strlen($bin) !== 32) {
            throw new RuntimeException('Failed to encode 256-bit GMP scalar.');
        }

        return $bin;
    }

    private static function requireGmp(): void
    {
        if (! extension_loaded('gmp')) {
            throw new RuntimeException('ext-gmp is required for native GOST R 34.10-2012-256 verification.');
        }
    }

    /** @return list<string> */
    private static function streebogMatrixABytes(): array
    {
        $rows = [];
        foreach (self::STREEBOG_MATRIX_A_HEX as $hex) {
            $bin = hex2bin($hex);
            if ($bin === false) {
                throw new RuntimeException('Invalid Streebog matrix constant.');
            }
            $rows[] = $bin;
        }

        return $rows;
    }

    /** @return list<string> */
    private static function streebogRoundConstantBytes(): array
    {
        $constants = [];
        foreach (self::STREEBOG_ROUND_CONSTANTS_HEX as $hex) {
            $bin = hex2bin($hex);
            if ($bin === false) {
                throw new RuntimeException('Invalid Streebog round constant.');
            }
            $constants[] = $bin;
        }

        return $constants;
    }

    private static function add512(string $a, string $b): string
    {
        $out = str_repeat("\x00", 64);
        $carry = 0;
        for ($i = 63; $i >= 0; $i--) {
            $sum = ord($a[$i]) + ord($b[$i]) + $carry;
            $out[$i] = chr($sum & 0xFF);
            $carry = $sum >> 8;
        }

        return $out;
    }

    private static function add512Int(string $a, int $val): string
    {
        return self::add512($a, str_repeat("\x00", 56).pack('J', $val));
    }

    /** @param list<string> $matrixA */
    private static function streebogLps(string $state, array $matrixA): string
    {
        $transposed = str_repeat("\x00", 64);
        for ($i = 0; $i < 64; $i++) {
            $r = $i >> 3;
            $c = $i & 7;
            $transposed[($c << 3) | $r] = chr(self::STREEBOG_PI[ord($state[$i])]);
        }

        $out = '';
        for ($block = 0; $block < 8; $block++) {
            $acc = "\x00\x00\x00\x00\x00\x00\x00\x00";
            for ($byte = 0; $byte < 8; $byte++) {
                $val = ord($transposed[$block * 8 + $byte]);
                for ($bit = 0; $bit < 8; $bit++) {
                    if (($val & (0x80 >> $bit)) !== 0) {
                        $acc ^= $matrixA[$byte * 8 + $bit];
                    }
                }
            }
            $out .= $acc;
        }

        return $out;
    }

    /**
     * @param  list<string>  $matrixA
     * @param  list<string>  $roundConstants
     */
    private static function streebogEncrypt(string $key, string $message, array $matrixA, array $roundConstants): string
    {
        $state = $key ^ $message;
        for ($i = 0; $i < 12; $i++) {
            $state = self::streebogLps($state, $matrixA);
            $key = self::streebogLps($key ^ $roundConstants[$i], $matrixA);
            $state ^= $key;
        }

        return $state;
    }

    /**
     * @param  list<string>  $matrixA
     * @param  list<string>  $roundConstants
     */
    private static function streebogGN(string $n, string $h, string $m, array $matrixA, array $roundConstants): string
    {
        $key = self::streebogLps($h ^ $n, $matrixA);
        $encrypted = self::streebogEncrypt($key, $m, $matrixA, $roundConstants);

        return $encrypted ^ $h ^ $m;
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

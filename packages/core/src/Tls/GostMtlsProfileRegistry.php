<?php

declare(strict_types=1);

namespace Proxyma\Tls;

use InvalidArgumentException;
use Packman\Attributes\Api;
use RuntimeException;

/**
 * Configuration registry for client GOST TLS 1.3 / TLS 1.2 mTLS profiles
 * (`GOST2012-GOST8912-GOST8912` and `TLS_GOSTR341112_256_*`) with strict
 * certificate isolation per `(tenantId, gatewayId)` and optional `draft_only` binding.
 */
#[Api(since: '1.0')]
final class GostMtlsProfileRegistry
{
    public const string TLS_1_2 = 'TLSv1.2';

    public const string TLS_1_3 = 'TLSv1.3';

    public const string CIPHER_GOST_2012_TLS12 = 'GOST2012-GOST8912-GOST8912';

    public const string CIPHER_GOST_2012_KUZNYECHIK = 'TLS_GOSTR341112_256_WITH_KUZNYECHIK_CTR_OMAC';

    public const string CIPHER_GOST_2012_MAGMA = 'TLS_GOSTR341112_256_WITH_MAGMA_CTR_OMAC';

    public const string CIPHER_GOST_2012_28147 = 'TLS_GOSTR341112_256_WITH_28147_CNT_IMIT';

    /** @var list<string> */
    public const array ALLOWED_CIPHER_SUITES = [
        self::CIPHER_GOST_2012_TLS12,
        self::CIPHER_GOST_2012_KUZNYECHIK,
        self::CIPHER_GOST_2012_MAGMA,
        self::CIPHER_GOST_2012_28147,
    ];

    /**
     * @var array<string, array{
     *     tenant_id: string,
     *     gateway_id: string,
     *     tls_version: 'TLSv1.2'|'TLSv1.3',
     *     cipher_suites: list<string>,
     *     client_cert_ref: string,
     *     client_key_ref: string,
     *     ca_bundle_ref: string,
     *     verify_peer: true,
     *     verify_peer_name: true,
     *     engine: string,
     *     draft_only: bool
     * }>
     */
    private array $profiles = [];

    /**
     * Register an isolated client GOST mTLS profile bound strictly to `(tenantId, gatewayId)`.
     *
     * @param  list<string>  $cipherSuites
     */
    public function register(
        string $tenantId,
        string $gatewayId,
        string $clientCertRef,
        string $clientKeyRef,
        string $caBundleRef,
        string $tlsVersion = self::TLS_1_2,
        array $cipherSuites = [
            self::CIPHER_GOST_2012_TLS12,
            self::CIPHER_GOST_2012_KUZNYECHIK,
            self::CIPHER_GOST_2012_MAGMA,
        ],
        string $engine = 'gost',
        bool $draftOnly = false,
    ): void {
        $tenantId = self::requireIdentifier($tenantId, 'tenant_id');
        $gatewayId = self::requireIdentifier($gatewayId, 'gateway_id');
        $clientCertRef = self::requireIdentifier($clientCertRef, 'client_cert_ref');
        $clientKeyRef = self::requireIdentifier($clientKeyRef, 'client_key_ref');
        $caBundleRef = self::requireIdentifier($caBundleRef, 'ca_bundle_ref');
        $engine = self::requireIdentifier($engine, 'engine');

        $validatedTlsVersion = match ($tlsVersion) {
            self::TLS_1_2 => self::TLS_1_2,
            self::TLS_1_3 => self::TLS_1_3,
            default => throw new InvalidArgumentException("Unsupported GOST TLS version [$tlsVersion]."),
        };
        if ($cipherSuites === []) {
            throw new InvalidArgumentException('At least one GOST cipher suite is required.');
        }

        $validatedCiphers = [];
        foreach ($cipherSuites as $suite) {
            if (! self::isAllowedGostCipher($suite)) {
                throw new InvalidArgumentException("Cipher suite [$suite] is not an allowed GOST TLS suite.");
            }
            $validatedCiphers[] = $suite;
        }

        $key = self::compositeKey($tenantId, $gatewayId);
        $this->profiles[$key] = [
            'tenant_id' => $tenantId,
            'gateway_id' => $gatewayId,
            'tls_version' => $validatedTlsVersion,
            'cipher_suites' => array_values(array_unique($validatedCiphers)),
            'client_cert_ref' => $clientCertRef,
            'client_key_ref' => $clientKeyRef,
            'ca_bundle_ref' => $caBundleRef,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'engine' => $engine,
            'draft_only' => $draftOnly,
        ];
    }

    /**
     * Resolve the GOST mTLS profile strictly for the calling `(tenantId, gatewayId)`.
     * Never falls back across tenants or gateways.
     *
     * @return array{
     *     tenant_id: string,
     *     gateway_id: string,
     *     tls_version: 'TLSv1.2'|'TLSv1.3',
     *     cipher_suites: list<string>,
     *     client_cert_ref: string,
     *     client_key_ref: string,
     *     ca_bundle_ref: string,
     *     verify_peer: true,
     *     verify_peer_name: true,
     *     engine: string,
     *     draft_only: bool
     * }
     */
    public function resolveForTenant(string $tenantId, string $gatewayId): array
    {
        $tenantId = self::requireIdentifier($tenantId, 'tenant_id');
        $gatewayId = self::requireIdentifier($gatewayId, 'gateway_id');

        $profile = $this->profiles[self::compositeKey($tenantId, $gatewayId)] ?? null;
        if ($profile === null || $profile['tenant_id'] !== $tenantId || $profile['gateway_id'] !== $gatewayId) {
            throw new RuntimeException(
                sprintf('GOST mTLS profile not found for tenant [%s] and gateway [%s].', $tenantId, $gatewayId),
                404,
            );
        }

        return $profile;
    }

    public function has(string $tenantId, string $gatewayId): bool
    {
        return isset($this->profiles[self::compositeKey(trim($tenantId), trim($gatewayId))]);
    }

    public function isDraftOnly(string $tenantId, string $gatewayId): bool
    {
        $profile = $this->profiles[self::compositeKey(trim($tenantId), trim($gatewayId))] ?? null;

        return $profile !== null && $profile['draft_only'];
    }

    /**
     * Build sanitized OpenSSL / cURL transport context options for a tenant gateway.
     *
     * @return array{
     *     ssl_version: 'TLSv1.2'|'TLSv1.3',
     *     cipher_list: string,
     *     client_cert_ref: string,
     *     client_key_ref: string,
     *     ca_bundle_ref: string,
     *     verify_peer: true,
     *     verify_peer_name: true,
     *     openssl_engine: string,
     *     draft_only: bool
     * }
     */
    public function transportOptions(string $tenantId, string $gatewayId): array
    {
        $profile = $this->resolveForTenant($tenantId, $gatewayId);

        return [
            'ssl_version' => $profile['tls_version'],
            'cipher_list' => implode(':', $profile['cipher_suites']),
            'client_cert_ref' => $profile['client_cert_ref'],
            'client_key_ref' => $profile['client_key_ref'],
            'ca_bundle_ref' => $profile['ca_bundle_ref'],
            'verify_peer' => true,
            'verify_peer_name' => true,
            'openssl_engine' => $profile['engine'],
            'draft_only' => $profile['draft_only'],
        ];
    }

    public static function isAllowedGostCipher(string $suite): bool
    {
        if (in_array($suite, self::ALLOWED_CIPHER_SUITES, true)) {
            return true;
        }

        return str_starts_with($suite, 'TLS_GOSTR341112_256_')
            && preg_match('/\ATLS_GOSTR341112_256_[A-Z0-9_]+\z/', $suite) === 1;
    }

    private static function compositeKey(string $tenantId, string $gatewayId): string
    {
        return $tenantId."\0".$gatewayId;
    }

    private static function requireIdentifier(string $value, string $field): string
    {
        $trimmed = trim($value);
        if ($trimmed === '') {
            throw new InvalidArgumentException("GOST mTLS profile field [$field] must be non-empty.");
        }

        return $trimmed;
    }
}

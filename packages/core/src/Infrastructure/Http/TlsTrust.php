<?php

declare(strict_types=1);

namespace Proxyma\Infrastructure\Http;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Proxyma\Contracts\Security\TlsTrustPolicy;
use Proxyma\Domain\Catalog\CanonicalOrigin;
use Proxyma\Domain\Execution\ContentHash;
use Proxyma\Domain\Execution\TlsTrustConfiguration;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Infrastructure\Database\ConnectionScope;

#[Api(since: '1.0')]
final readonly class TlsTrust implements TlsTrustPolicy
{
    private const int MAX_PEM_BYTES = 4 * 1024 * 1024;

    /** @var array<string, string> */
    private array $originBundles;

    /** @var array<string, string> */
    private array $proxyBundles;

    /** @var array<string, array{cert_path: string, key_path: string}> */
    private array $originClientCerts;

    /** @var array<string, array{cert_path: string, key_path: string}> */
    private array $proxyClientCerts;

    /**
     * @param  array<array-key, mixed>  $originBundles
     * @param  array<array-key, mixed>  $proxyBundles
     * @param  array<array-key, mixed>  $originClientCerts
     * @param  array<array-key, mixed>  $proxyClientCerts
     */
    public function __construct(
        private ConnectionScope $scope,
        array $originBundles = [],
        array $proxyBundles = [],
        array $originClientCerts = [],
        array $proxyClientCerts = [],
    ) {
        $this->originBundles = $this->normalize($originBundles);
        $this->proxyBundles = $this->normalize($proxyBundles);
        $this->originClientCerts = $this->normalizeClientCerts($originClientCerts);
        $this->proxyClientCerts = $this->normalizeClientCerts($proxyClientCerts);
    }

    public function tlsConfigurationFor(CanonicalOrigin $origin, Uuid $targetId): TlsTrustConfiguration
    {
        return $this->configuration($origin->host, $this->originBundles, $this->originClientCerts);
    }

    public function proxyConfigurationFor(string $originalHost): TlsTrustConfiguration
    {
        return $this->configuration($originalHost, $this->proxyBundles, $this->proxyClientCerts);
    }

    /**
     * @param  array<array-key, mixed>  $bundles
     * @return array<string, string>
     */
    private function normalize(array $bundles): array
    {
        $normalized = [];
        foreach ($bundles as $host => $path) {
            if (! is_string($host) || ! is_string($path) || $path === '') {
                throw new InvalidArgumentException('TLS trust requires one CA bundle path per normalized host.');
            }
            $key = CanonicalOrigin::normalizeHost($host);
            if (isset($normalized[$key])) {
                throw new InvalidArgumentException('TLS trust requires one CA bundle path per normalized host.');
            }
            new TlsTrustConfiguration(caBundlePath: $path);
            $normalized[$key] = $path;
        }

        return $normalized;
    }

    /**
     * @param  array<array-key, mixed>  $clientCerts
     * @return array<string, array{cert_path: string, key_path: string}>
     */
    private function normalizeClientCerts(array $clientCerts): array
    {
        $normalized = [];
        foreach ($clientCerts as $host => $pair) {
            if (! is_string($host) || ! is_array($pair)) {
                throw new InvalidArgumentException('Client mTLS configuration requires host-keyed cert_path/key_path pairs.');
            }
            $certPath = $pair['cert_path'] ?? null;
            $keyPath = $pair['key_path'] ?? null;
            if (! is_string($certPath) || $certPath === '' || ! is_string($keyPath) || $keyPath === '') {
                throw new InvalidArgumentException('Client mTLS configuration requires non-empty cert_path and key_path.');
            }
            $key = CanonicalOrigin::normalizeHost($host);
            if (isset($normalized[$key])) {
                throw new InvalidArgumentException('Client mTLS configuration requires one certificate pair per normalized host.');
            }
            new TlsTrustConfiguration(clientCertPath: $certPath, clientKeyPath: $keyPath);
            $normalized[$key] = ['cert_path' => $certPath, 'key_path' => $keyPath];
        }

        return $normalized;
    }

    /**
     * @param  array<string, string>  $bundles
     * @param  array<string, array{cert_path: string, key_path: string}>  $clientCerts
     */
    private function configuration(string $originalHost, array $bundles, array $clientCerts): TlsTrustConfiguration
    {
        $this->scope->assertOutsideTransaction();
        $host = CanonicalOrigin::normalizeHost($originalHost);
        $path = $bundles[$host] ?? null;
        $bundleSha256 = null;

        if ($path !== null) {
            $bytes = $this->readPemCertificates($path, 'Configured TLS CA bundle is unavailable or invalid.');
            $bundleSha256 = ContentHash::of($bytes);
        }

        $clientPair = $clientCerts[$host] ?? null;
        $clientCertPath = null;
        $clientKeyPath = null;
        $clientCertSha256 = null;
        $clientKeySha256 = null;

        if ($clientPair !== null) {
            $clientCertPath = $clientPair['cert_path'];
            $clientKeyPath = $clientPair['key_path'];
            $certBytes = $this->readPemCertificates($clientCertPath, 'Configured client mTLS certificate is unavailable or invalid.');
            $keyBytes = $this->readMatchingPrivateKey($clientKeyPath, $certBytes);
            $clientCertSha256 = ContentHash::of($certBytes);
            $clientKeySha256 = ContentHash::of($keyBytes);
        }

        return new TlsTrustConfiguration(
            caBundlePath: $path,
            caBundleSha256: $bundleSha256,
            clientCertPath: $clientCertPath,
            clientKeyPath: $clientKeyPath,
            clientCertSha256: $clientCertSha256,
            clientKeySha256: $clientKeySha256,
        );
    }

    private function readPemCertificates(string $path, string $errorMessage): string
    {
        if (! is_file($path) || ! is_readable($path) || filesize($path) > self::MAX_PEM_BYTES) {
            throw new InvalidArgumentException($errorMessage);
        }
        $bytes = @file_get_contents($path, length: self::MAX_PEM_BYTES + 1);
        if (! is_string($bytes) || strlen($bytes) > self::MAX_PEM_BYTES || preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $bytes, $matches) < 1
            || trim((string) preg_replace('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', '', $bytes)) !== '') {
            throw new InvalidArgumentException($errorMessage);
        }
        foreach ($matches[0] as $certificate) {
            if (@openssl_x509_read($certificate) === false) {
                throw new InvalidArgumentException($errorMessage);
            }
        }

        return $bytes;
    }

    private function readMatchingPrivateKey(string $path, string $certificate): string
    {
        $errorMessage = 'Configured client mTLS private key is unavailable or invalid.';
        if (! is_file($path) || ! is_readable($path) || filesize($path) > self::MAX_PEM_BYTES) {
            throw new InvalidArgumentException($errorMessage);
        }
        $bytes = @file_get_contents($path, length: self::MAX_PEM_BYTES + 1);
        if (! is_string($bytes) || strlen($bytes) > self::MAX_PEM_BYTES || ($key = @openssl_pkey_get_private($bytes, '')) === false) {
            throw new InvalidArgumentException($errorMessage);
        }
        if (! openssl_x509_check_private_key($certificate, $key)) {
            throw new InvalidArgumentException('Configured client mTLS certificate and private key do not match.');
        }

        return $bytes;
    }
}

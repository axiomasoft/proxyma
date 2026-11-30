<?php

declare(strict_types=1);

namespace Proxyma\Configuration;

use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;

/**
 * CA bundle and client mTLS certificate/key path maps for upstream origin and proxy TLS verification.
 */
#[Api(since: '1.0')]
final readonly class TlsOptions implements OptionsFactory
{
    /**
     * @param  array<string, string>  $originBundles
     * @param  array<string, string>  $proxyBundles
     * @param  array<string, array{cert_path: string, key_path: string}>  $originClientCerts
     * @param  array<string, array{cert_path: string, key_path: string}>  $proxyClientCerts
     */
    public function __construct(
        public array $originBundles = [],
        public array $proxyBundles = [],
        public array $originClientCerts = [],
        public array $proxyClientCerts = [],
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'proxyma.tls'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys($config, ['origin_bundles', 'proxy_bundles', 'origin_client_certs', 'proxy_client_certs'], $path);

        $originBundles = self::readBundleMap($validator, $path.'.origin_bundles', $config['origin_bundles'] ?? []);
        $proxyBundles = self::readBundleMap($validator, $path.'.proxy_bundles', $config['proxy_bundles'] ?? []);
        $originClientCerts = self::readClientCertMap($validator, $path.'.origin_client_certs', $config['origin_client_certs'] ?? []);
        $proxyClientCerts = self::readClientCertMap($validator, $path.'.proxy_client_certs', $config['proxy_client_certs'] ?? []);

        $validator->failIfAny();

        return new self($originBundles, $proxyBundles, $originClientCerts, $proxyClientCerts);
    }

    /** @return array<string, array{cert_path: string, key_path: string}> */
    private static function readClientCertMap(ConfigurationValidator $validator, string $path, mixed $value): array
    {
        if (! is_array($value)) {
            $validator->add($path, 'must be a map of host patterns to client certificate/key path pairs');

            return [];
        }

        $certs = [];

        foreach ($value as $host => $pair) {
            if (! is_string($host) || $host === '' || ! is_array($pair)) {
                $validator->add($path, 'client certificate entries require non-empty string host keys and cert/key maps');

                continue;
            }

            $validator->rejectUnknownKeys($pair, ['cert_path', 'key_path'], $path.'.'.$host);
            $certPath = $pair['cert_path'] ?? null;
            $keyPath = $pair['key_path'] ?? null;

            if (! is_string($certPath) || $certPath === '' || ! is_string($keyPath) || $keyPath === '') {
                $validator->add($path.'.'.$host, 'requires non-empty string cert_path and key_path');

                continue;
            }

            $certs[$host] = ['cert_path' => $certPath, 'key_path' => $keyPath];
        }

        return $certs;
    }

    /** @return array<string, string> */
    private static function readBundleMap(ConfigurationValidator $validator, string $path, mixed $value): array
    {
        if (! is_array($value)) {
            $validator->add($path, 'must be a map of host patterns to CA bundle paths');

            return [];
        }

        $bundles = [];

        foreach ($value as $host => $caPath) {
            if (! is_string($host) || $host === '' || ! is_string($caPath) || $caPath === '') {
                $validator->add($path, 'bundle entries require non-empty string host keys and CA file paths');

                continue;
            }

            $bundles[$host] = $caPath;
        }

        return $bundles;
    }
}

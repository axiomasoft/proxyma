<?php

declare(strict_types=1);

namespace Proxyma\Domain\Execution;

use InvalidArgumentException;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final readonly class TlsTrustConfiguration
{
    public function __construct(
        public bool $verifyPeer = true,
        public bool $verifyHost = true,
        public ?string $caBundlePath = null,
        public ?ContentHash $pinnedCertificateSha256 = null,
        public ?ContentHash $caBundleSha256 = null,
        public ?string $clientCertPath = null,
        public ?string $clientKeyPath = null,
        public ?ContentHash $clientCertSha256 = null,
        public ?ContentHash $clientKeySha256 = null,
        public ?ContentHash $pinnedPublicKeySha256 = null,
    ) {
        if (! $verifyPeer || ! $verifyHost) {
            throw new InvalidArgumentException('Peer and host TLS verification cannot be disabled in Proxyma.');
        }

        if ($caBundlePath !== null && ($caBundlePath === '' || preg_match('/[\x00-\x1f\x7f]/', $caBundlePath) === 1)) {
            throw new InvalidArgumentException('CA bundle path must be a valid non-empty file path.');
        }

        if (($clientCertPath === null) !== ($clientKeyPath === null)) {
            throw new InvalidArgumentException('Client mTLS requires both certificate and private key paths.');
        }

        foreach (['Client certificate' => $clientCertPath, 'Client key' => $clientKeyPath] as $label => $path) {
            if ($path !== null && ($path === '' || preg_match('/[\x00-\x1f\x7f]/', $path) === 1)) {
                throw new InvalidArgumentException("{$label} path must be a valid non-empty file path.");
            }
        }
    }
}

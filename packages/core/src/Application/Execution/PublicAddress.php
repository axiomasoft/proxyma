<?php

declare(strict_types=1);

namespace Proxyma\Application\Execution;

use Packman\Attributes\Internal;
use Symfony\Component\HttpFoundation\IpUtils;

#[Internal]
final class PublicAddress
{
    public static function allows(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE) !== false
            && ! IpUtils::checkIp($address, [
                '0.0.0.0/8', '100.64.0.0/10', '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24',
                '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
                '::/96', '::ffff:0:0/96', '::ffff:0:0:0/96', '64:ff9b::/96', '64:ff9b:1::/48', '100::/64', '100:0:0:1::/64',
                '2001::/23', '2001:db8::/32', '2002::/16', '3ffe::/16', '3fff::/20', '5f00::/16', 'fc00::/7', 'fec0::/10', 'fe80::/10', 'ff00::/8',
            ]);
    }
}

<?php

declare(strict_types=1);

namespace Proxyma\Application\Execution;

use Packman\Attributes\Api;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Execution\ProxyDestination;
use Proxyma\Infrastructure\Http\DnsResolver;
use Proxyma\Infrastructure\Http\TransportDoctor;
use RuntimeException;

#[Api(since: '1.0')]
final readonly class ProxyResolver
{
    /** @param array<string, list<string>> $privateProxies Exact proxy host and canonical IP bindings. */
    public function __construct(private DnsResolver $dns, private array $privateProxies = []) {}

    public function resolve(Endpoint $endpoint, int $timeoutMs): ProxyDestination
    {
        return ProxyDestination::fromResolver($this, $endpoint, $timeoutMs);
    }

    public function validatedAddress(Endpoint $endpoint, int $timeoutMs): string
    {
        TransportDoctor::assertProtocol($endpoint->protocol);
        $addresses = $this->dns->resolve(host: $endpoint->host, timeoutMs: $timeoutMs);
        if ($addresses === []) {
            throw new RuntimeException('Proxy DNS returned no addresses.');
        }

        $canonicalAddresses = [];
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new RuntimeException('Proxy DNS returned an invalid address.');
            }
            $canonical = (string) inet_ntop((string) inet_pton($address));
            if (! PublicAddress::allows($canonical) && ! in_array($canonical, $this->privateProxies[$endpoint->host] ?? [], true)) {
                throw new RuntimeException('Proxy address denied.');
            }
            $canonicalAddresses[] = $canonical;
        }

        return $canonicalAddresses[0];
    }
}

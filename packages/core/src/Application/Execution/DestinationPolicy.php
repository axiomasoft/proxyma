<?php

declare(strict_types=1);

namespace Proxyma\Application\Execution;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Proxyma\Contracts\Execution\DestinationResolver;
use Proxyma\Domain\Catalog\Target;
use Proxyma\Domain\Execution\ExecutionContext;
use Proxyma\Domain\Execution\ResolvedUrl;
use Proxyma\Domain\Execution\SafeUrl;
use Proxyma\Infrastructure\Http\DnsResolver;

#[Api(since: '1.0')]
final readonly class DestinationPolicy implements DestinationResolver
{
    /**
     * @param  array<string, array<string, list<string>>>  $privateTargets  Exact target ID, host and IP bindings.
     * @param  list<int>  $allowedPorts
     * @param  array<string, list<string>>  $allowedRedirectOrigins  Optional allowed redirect origins/hosts per target ID.
     */
    public function __construct(
        private DnsResolver $dns,
        private array $privateTargets = [],
        private array $allowedPorts = [80, 443],
        private array $allowedRedirectOrigins = [],
    ) {}

    public function resolve(SafeUrl $url, ExecutionContext $context, int $timeoutMs, ?Target $target = null): ResolvedUrl
    {
        return ResolvedUrl::fromPolicy($this, $url, $context, $timeoutMs, $target);
    }

    /** @return array{non-empty-list<string>, Target} */
    public function validatedAddresses(SafeUrl $url, ExecutionContext $context, int $timeoutMs, ?Target $target): array
    {
        $originAllowed = $target !== null && (
            $target->origin->equals($url->origin)
            || in_array($url->origin->value(), $this->allowedRedirectOrigins[$target->id->value] ?? [], true)
            || in_array($url->origin->host, $this->allowedRedirectOrigins[$target->id->value] ?? [], true)
        );
        if ($target === null || $target->isRetired() || ! $originAllowed
            || ! in_array($url->origin->port, $this->allowedPorts, true)) {
            throw new InvalidArgumentException('Destination target or port denied.');
        }
        $host = $url->origin->host;
        $addresses = $this->dns->resolve($host, $timeoutMs);
        if ($addresses === []) {
            throw new InvalidArgumentException('DNS returned no addresses.');
        }
        $validated = [];
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                throw new InvalidArgumentException('DNS returned an invalid address.');
            }
            $address = (string) inet_ntop((string) inet_pton($address));
            if (! PublicAddress::allows($address) && ! in_array($address, $this->privateTargets[$target->id->value][$host] ?? [], true)) {
                throw new InvalidArgumentException('Destination address denied.');
            }
            if (! in_array($address, $validated, true)) {
                $validated[] = $address;
            }
        }

        return [$validated, $target];
    }

    public function resolveRedirect(string $location, ExecutionContext $context, int $timeoutMs, Target $target): ResolvedUrl
    {
        return $this->resolve(new SafeUrl($location), $context, $timeoutMs, $target);
    }
}

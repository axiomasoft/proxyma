<?php

declare(strict_types=1);

namespace Proxyma\Domain\Catalog\Events;

use Packman\Attributes\Api;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\Endpoint;

#[Api(since: '1.1')]
final readonly class EndpointRetired
{
    public function __construct(
        public Endpoint $endpoint,
        public CatalogMutationActor $actor,
    ) {}
}

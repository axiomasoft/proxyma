<?php

declare(strict_types=1);

namespace Proxyma\Domain\Catalog\Events;

use Packman\Attributes\Api;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\RouteProfile;

#[Api(since: '1.1')]
final readonly class RouteProfileUpserted
{
    public function __construct(
        public RouteProfile $profile,
        public bool $wasCreated,
        public CatalogMutationActor $actor,
    ) {}
}

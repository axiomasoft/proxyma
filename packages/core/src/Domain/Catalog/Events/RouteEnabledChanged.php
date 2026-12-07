<?php

declare(strict_types=1);

namespace Proxyma\Domain\Catalog\Events;

use Packman\Attributes\Api;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Catalog\Route;

#[Api(since: '1.1')]
final readonly class RouteEnabledChanged
{
    public function __construct(
        public Route $route,
        public bool $previousEnabled,
        public CatalogMutationActor $actor,
    ) {}
}

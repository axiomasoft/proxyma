<?php

declare(strict_types=1);

namespace Proxyma\Contracts\Catalog;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\RouteProfile;
use Proxyma\Domain\Catalog\Target;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;

#[Spi(kind: SpiKind::Call, since: '1.0')]
interface CatalogQueries
{
    public function findEndpoint(TenantKey $tenant, Uuid $endpointId): ?Endpoint;

    public function findRoute(TenantKey $tenant, Uuid $routeId): ?Route;

    public function findProfile(TenantKey $tenant, Uuid $profileId): ?RouteProfile;

    public function findTarget(TenantKey $tenant, Uuid $targetId): ?Target;

    /**
     * @return list<Route>
     */
    public function routesForProfile(TenantKey $tenant, Uuid $profileId): array;

    public function findProfileByKey(TenantKey $tenant, string $profileKey): ?RouteProfile;

    /**
     * @return list<RouteProfile>
     */
    public function profilesForRoute(TenantKey $tenant, Uuid $routeId): array;

    /**
     * @return list<Route>
     */
    public function routesForEndpoint(TenantKey $tenant, Uuid $endpointId): array;

    /**
     * @param  list<Uuid>  $endpointIds
     * @return array<string, list<Route>>
     */
    public function routesForEndpoints(TenantKey $tenant, array $endpointIds): array;

    /**
     * @return list<RouteProfile>
     */
    public function listActiveProfiles(TenantKey $tenant): array;

    /**
     * @return list<Route>
     */
    public function listActiveRoutes(TenantKey $tenant, ?RouteKind $kind = null): array;

    /**
     * @param  list<Uuid>  $endpointIds
     * @return array<string, Endpoint>
     */
    public function findEndpointsByIds(TenantKey $tenant, array $endpointIds): array;
}

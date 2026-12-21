<?php

declare(strict_types=1);

namespace Proxyma\Infrastructure\Database;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Packman\Attributes\Api;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Application\Authorization\CatalogAccess;
use Proxyma\Application\Catalog\CatalogInvalidMutation;
use Proxyma\Application\Catalog\CatalogStorageFailure;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Contracts\Catalog\RouteAccessChecks;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\RouteProfile;
use Proxyma\Domain\Catalog\SharedRouteGrant;
use Proxyma\Domain\Catalog\Target;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Audit\CatalogAudit;
use Proxyma\Infrastructure\Security\SharedRouteStorage;
use Proxyma\Internal\Database\RowValues;

/** @internal */
#[Api(since: '1.0')]
final readonly class DatabaseCatalogQueries implements CatalogQueries, RouteAccessChecks
{
    private const string COLLECTION_SENTINEL = '00000000-0000-0000-0000-000000000001';

    public function __construct(private Connection $db, private CatalogAccess $access, private bool $recordReadAudit = true) {}

    public function findEndpoint(TenantKey $tenant, Uuid $endpointId): ?Endpoint
    {
        return $this->read('endpoints', 'catalog.endpoint.read', $tenant, $endpointId, function () use ($tenant, $endpointId): ?Endpoint {
            $row = $this->row('endpoints', $tenant, $endpointId);

            return $row === null ? null : CatalogRowMapper::endpoint($row);
        });
    }

    public function findRoute(TenantKey $tenant, Uuid $routeId): ?Route
    {
        return $this->read('routes', 'catalog.route.read', $tenant, $routeId, fn (): ?Route => $this->accessibleRoute($tenant, $routeId));
    }

    public function findProfile(TenantKey $tenant, Uuid $profileId): ?RouteProfile
    {
        return $this->read('route_profiles', 'catalog.profile.read', $tenant, $profileId, function () use ($tenant, $profileId): ?RouteProfile {
            $row = $this->row('route_profiles', $tenant, $profileId);
            if ($row === null) {
                return null;
            }

            return CatalogRowMapper::profile($row, $this->members($tenant, $profileId));
        });
    }

    public function findTarget(TenantKey $tenant, Uuid $targetId): ?Target
    {
        return $this->read('targets', 'catalog.target.read', $tenant, $targetId, function () use ($tenant, $targetId): ?Target {
            $row = $this->row('targets', $tenant, $targetId);

            return $row === null ? null : CatalogRowMapper::target($row);
        });
    }

    public function routesForProfile(TenantKey $tenant, Uuid $profileId): array
    {
        $context = $this->access->authorize($tenant, 'catalog.profile.select', $profileId);
        try {
            $profile = $this->row('route_profiles', $tenant, $profileId);
            $routes = [];
            if ($profile !== null && RowValues::col($profile, 'retired_at') === null) {
                $members = PackageSchema::query($this->db, 'route_profile_members')
                    ->where('tenant_key', $tenant->value)->where('profile_id', $profileId->value)->orderBy('position')->get();
                foreach ($members as $member) {
                    $id = new Uuid(RowValues::colStr($member, 'route_id'));
                    $this->access->authorize($tenant, 'catalog.route.select', $id);
                    $route = $this->accessibleRoute($tenant, $id);
                    if ($route === null || $route->tenantKey->value !== RowValues::colStr($member, 'route_owner_tenant_key')
                        || $route->accessGrant?->id->value !== RowValues::colNullableStr($member, 'shared_grant_id')) {
                        throw new AuthorizationDenied;
                    }
                    $routes[] = $route;
                }
            }
            new CatalogAudit($this->db, $this->recordReadAudit)->read('route_profiles', $profileId, 'catalog.profile.select', $context, $profile === null ? 0 : RowValues::colInt($profile, 'revision'));

            return $routes;
        } catch (QueryException) {
            throw new CatalogStorageFailure;
        }
    }

    public function findProfileByKey(TenantKey $tenant, string $profileKey): ?RouteProfile
    {
        $this->access->authorize($tenant, 'catalog.profile.read', new Uuid(self::COLLECTION_SENTINEL));
        try {
            $row = PackageSchema::query($this->db, 'route_profiles')
                ->where('tenant_key', $tenant->value)
                ->where('profile_key', $profileKey)
                ->whereNull('retired_at')
                ->first();
            if ($row === null) {
                return null;
            }

            return CatalogRowMapper::profile($row, $this->members($tenant, new Uuid(RowValues::colStr($row, 'id'))));
        } catch (QueryException) {
            throw new CatalogStorageFailure;
        }
    }

    public function profilesForRoute(TenantKey $tenant, Uuid $routeId): array
    {
        $this->access->authorize($tenant, 'catalog.route.read', $routeId);
        $this->access->authorize($tenant, 'catalog.profile.list', new Uuid(self::COLLECTION_SENTINEL));
        try {
            $route = $this->accessibleRoute($tenant, $routeId);
            if ($route === null) {
                return [];
            }

            $t = PackageSchema::tables($this->db);
            $grantId = $route->accessGrant?->id->value;
            $rows = $this->db->table($t['route_profiles'].' as p')
                ->join($t['route_profile_members'].' as m', static function (JoinClause $join): void {
                    $join->on('m.profile_id', '=', 'p.id')
                        ->on('m.tenant_key', '=', 'p.tenant_key');
                })
                ->where('p.tenant_key', $tenant->value)
                ->whereNull('p.retired_at')
                ->where('m.route_id', $routeId->value)
                ->where('m.route_owner_tenant_key', $route->tenantKey->value)
                ->when(
                    $grantId === null,
                    static fn (Builder $query): Builder => $query->whereNull('m.shared_grant_id'),
                    static fn (Builder $query): Builder => $query->where('m.shared_grant_id', $grantId),
                )
                ->select('p.*')
                ->orderBy('p.profile_key')
                ->orderBy('p.id')
                ->get()
                ->all();

            $profiles = $this->mapProfiles($tenant, $rows);
            foreach ($profiles as $profile) {
                $this->access->authorize($tenant, 'catalog.profile.read', $profile->id);
            }

            return $profiles;
        } catch (QueryException) {
            throw new CatalogStorageFailure;
        }
    }

    public function routesForEndpoint(TenantKey $tenant, Uuid $endpointId): array
    {
        $this->access->authorize($tenant, 'catalog.endpoint.read', $endpointId);
        $this->access->authorize($tenant, 'catalog.route.list', new Uuid(self::COLLECTION_SENTINEL));
        try {
            $rows = PackageSchema::query($this->db, 'routes')
                ->where('tenant_key', $tenant->value)
                ->where('endpoint_id', $endpointId->value)
                ->whereNull('retired_at')
                ->orderBy('route_key')
                ->orderBy('id')
                ->get()
                ->all();

            $routes = $this->mapRoutes($rows);
            foreach ($routes as $route) {
                $this->access->authorize($tenant, 'catalog.route.read', $route->id);
            }

            return $routes;
        } catch (QueryException) {
            throw new CatalogStorageFailure;
        }
    }

    public function routesForEndpoints(TenantKey $tenant, array $endpointIds): array
    {
        $this->access->authorize($tenant, 'catalog.route.list', new Uuid(self::COLLECTION_SENTINEL));
        $ids = self::uuidStrings($endpointIds);
        if ($ids === []) {
            return [];
        }

        try {
            $rows = PackageSchema::query($this->db, 'routes')
                ->where('tenant_key', $tenant->value)
                ->whereIn('endpoint_id', $ids)
                ->whereNull('retired_at')
                ->orderBy('route_key')
                ->orderBy('id')
                ->get()
                ->all();

            $grouped = [];
            foreach ($this->mapRoutes($rows) as $route) {
                if ($route->endpointId !== null) {
                    $grouped[$route->endpointId->value][] = $route;
                }
            }

            return $grouped;
        } catch (QueryException) {
            throw new CatalogStorageFailure;
        }
    }

    public function listActiveProfiles(TenantKey $tenant): array
    {
        $this->access->authorize($tenant, 'catalog.profile.list', new Uuid(self::COLLECTION_SENTINEL));
        try {
            $rows = PackageSchema::query($this->db, 'route_profiles')
                ->where('tenant_key', $tenant->value)
                ->whereNull('retired_at')
                ->orderBy('profile_key')
                ->orderBy('id')
                ->get()
                ->all();

            return $this->mapProfiles($tenant, $rows);
        } catch (QueryException) {
            throw new CatalogStorageFailure;
        }
    }

    public function listActiveRoutes(TenantKey $tenant, ?RouteKind $kind = null): array
    {
        $this->access->authorize($tenant, 'catalog.route.list', new Uuid(self::COLLECTION_SENTINEL));
        try {
            $ownedQuery = PackageSchema::query($this->db, 'routes')
                ->where('tenant_key', $tenant->value)
                ->where('enabled', true)
                ->whereNull('retired_at');
            if ($kind !== null) {
                $ownedQuery->where('kind', $kind->value);
            }
            $ownedRows = $ownedQuery->orderBy('route_key')->orderBy('id')->get()->all();

            $grantRows = PackageSchema::query($this->db, 'shared_route_grants')
                ->where('consumer_tenant_key', $tenant->value)
                ->whereNull('retired_at')
                ->get();
            $grantsByRouteId = [];
            foreach ($grantRows as $grantRow) {
                $grant = SharedRouteStorage::map($grantRow);
                $grantsByRouteId[$grant->routeId->value] = $grant;
            }

            $sharedRows = [];
            if ($grantsByRouteId !== []) {
                $sharedQuery = PackageSchema::query($this->db, 'routes')
                    ->whereIn('id', array_keys($grantsByRouteId))
                    ->where('enabled', true)
                    ->whereNull('retired_at');
                if ($kind !== null) {
                    $sharedQuery->where('kind', $kind->value);
                }
                $sharedRows = array_values(array_filter(
                    $sharedQuery->orderBy('route_key')->orderBy('id')->get()->all(),
                    static fn (object $row): bool => ($grantsByRouteId[RowValues::colStr($row, 'id')] ?? null)?->owner->value === RowValues::colStr($row, 'tenant_key'),
                ));
            }

            $routes = [
                ...$this->mapRoutes($ownedRows),
                ...$this->mapRoutes($sharedRows, $grantsByRouteId),
            ];
            usort($routes, static fn (Route $a, Route $b): int => [$a->routeKey, $a->id->value] <=> [$b->routeKey, $b->id->value]);

            return $routes;
        } catch (QueryException) {
            throw new CatalogStorageFailure;
        }
    }

    public function findEndpointsByIds(TenantKey $tenant, array $endpointIds): array
    {
        $this->access->authorize($tenant, 'catalog.endpoint.read', new Uuid(self::COLLECTION_SENTINEL));
        $ids = self::uuidStrings($endpointIds);
        if ($ids === []) {
            return [];
        }

        try {
            $rows = PackageSchema::query($this->db, 'endpoints')
                ->where('tenant_key', $tenant->value)
                ->whereIn('id', $ids)
                ->orderBy('id')
                ->get();

            $endpoints = [];
            foreach ($rows as $row) {
                $endpoint = CatalogRowMapper::endpoint($row);
                $endpoints[$endpoint->id->value] = $endpoint;
            }

            return $endpoints;
        } catch (QueryException) {
            throw new CatalogStorageFailure;
        }
    }

    public function assertCurrent(Route $prepared): void
    {
        try {
            $this->validatePrepared($prepared);
        } catch (QueryException) {
            throw new CatalogStorageFailure;
        }
    }

    private function validatePrepared(Route $prepared): void
    {
        if ($this->db->transactionLevel() === 0) {
            throw new CatalogInvalidMutation('Prepared route validation requires the owning transaction.');
        }
        $consumer = $prepared->accessGrant->consumer ?? $prepared->tenantKey;
        $this->access->authorize($consumer, 'catalog.route.select', $prepared->id);
        $t = PackageSchema::tables($this->db);
        if ($prepared->endpointId !== null) {
            $endpoint = $this->db->table($t['endpoints'])->where('tenant_key', $prepared->tenantKey->value)
                ->where('id', $prepared->endpointId->value)->sharedLock()->first();
            if ($endpoint === null || RowValues::col($endpoint, 'retired_at') !== null || RowValues::colInt($endpoint, 'revision') !== $prepared->endpointRevision) {
                throw new AuthorizationDenied;
            }
        }
        $this->db->table($t['routes'])->where('tenant_key', $prepared->tenantKey->value)->where('id', $prepared->id->value)->sharedLock()->first();
        if ($prepared->accessGrant !== null) {
            $this->db->table($t['shared_route_grants'])->where('tenant_key', $prepared->tenantKey->value)
                ->where('consumer_tenant_key', $consumer->value)->where('id', $prepared->accessGrant->id->value)->sharedLock()->first();
        }
        $current = $this->findRoute($consumer, $prepared->id);
        if ($current === null || ! $current->enabled || $current->isRetired()
            || $current->revision !== $prepared->revision || $current->credentialVersion !== $prepared->credentialVersion
            || $current->accessGrant?->id->value !== $prepared->accessGrant?->id->value
            || $current->accessGrant?->revision !== $prepared->accessGrant?->revision) {
            throw new AuthorizationDenied;
        }
    }

    private function accessibleRoute(TenantKey $tenant, Uuid $id): ?Route
    {
        $grant = null;
        $row = $this->row('routes', $tenant, $id);
        if ($row === null) {
            $grant = new SharedRouteStorage($this->db)->forConsumer($tenant, $id);
            $row = $grant === null ? null : $this->row('routes', $grant->owner, $id);
        }
        if ($row === null || ($grant !== null && RowValues::col($row, 'retired_at') !== null)) {
            return null;
        }
        $endpointId = RowValues::colNullableStr($row, 'endpoint_id');
        $endpoint = $endpointId === null ? null : $this->row('endpoints', new TenantKey(RowValues::colStr($row, 'tenant_key')), new Uuid($endpointId));
        if ($endpoint !== null && RowValues::col($endpoint, 'retired_at') !== null && $grant !== null) {
            return null;
        }

        return CatalogRowMapper::route(
            $row,
            $grant,
            $endpoint === null ? 1 : (RowValues::colNullableInt($endpoint, 'credential_version') ?? 1),
            $endpoint === null ? null : RowValues::colInt($endpoint, 'revision'),
        );
    }

    /** @return list<string> */
    private function members(TenantKey $tenant, Uuid $profileId): array
    {
        return RowValues::strList(PackageSchema::query($this->db, 'route_profile_members')
            ->where('tenant_key', $tenant->value)->where('profile_id', $profileId->value)->orderBy('position')->pluck('route_id')->all());
    }

    /**
     * @template T of Endpoint|Route|RouteProfile|Target
     *
     * @param  Closure(): ?T  $load
     * @return ?T
     */
    private function read(string $table, string $ability, TenantKey $tenant, Uuid $id, Closure $load): mixed
    {
        $context = $this->access->authorize($tenant, $ability, $id);
        try {
            $result = $load();
            new CatalogAudit($this->db, $this->recordReadAudit)->read($table, $id, $ability, $context, $result->revision ?? 0);

            return $result;
        } catch (QueryException) {
            throw new CatalogStorageFailure;
        }
    }

    /**
     * @param  array<int|string, object>  $rows
     * @param  array<string, SharedRouteGrant>  $grantsByRouteId
     * @return list<Route>
     */
    private function mapRoutes(array $rows, array $grantsByRouteId = []): array
    {
        if ($rows === []) {
            return [];
        }

        $endpointIds = [];
        foreach ($rows as $row) {
            $endpointId = RowValues::colNullableStr($row, 'endpoint_id');
            if ($endpointId !== null) {
                $endpointIds[$endpointId] = true;
            }
        }

        $endpointsById = [];
        if ($endpointIds !== []) {
            foreach (PackageSchema::query($this->db, 'endpoints')->whereIn('id', array_keys($endpointIds))->get() as $endpoint) {
                $endpointsById[RowValues::colStr($endpoint, 'id')] = $endpoint;
            }
        }

        $routes = [];
        foreach ($rows as $row) {
            $grant = $grantsByRouteId[RowValues::colStr($row, 'id')] ?? null;
            if ($grant !== null && RowValues::col($row, 'retired_at') !== null) {
                continue;
            }

            $endpointId = RowValues::colNullableStr($row, 'endpoint_id');
            $endpoint = $endpointId === null ? null : ($endpointsById[$endpointId] ?? null);
            if ($endpoint !== null && RowValues::colStr($endpoint, 'tenant_key') !== RowValues::colStr($row, 'tenant_key')) {
                $endpoint = null;
            }
            if ($endpoint !== null && RowValues::col($endpoint, 'retired_at') !== null && $grant !== null) {
                continue;
            }

            $routes[] = CatalogRowMapper::route(
                $row,
                $grant,
                $endpoint === null ? 1 : (RowValues::colNullableInt($endpoint, 'credential_version') ?? 1),
                $endpoint === null ? null : RowValues::colInt($endpoint, 'revision'),
            );
        }

        return $routes;
    }

    /**
     * @param  array<int|string, object>  $rows
     * @return list<RouteProfile>
     */
    private function mapProfiles(TenantKey $tenant, array $rows): array
    {
        if ($rows === []) {
            return [];
        }

        $profileIds = array_values(array_map(static fn (object $row): string => RowValues::colStr($row, 'id'), $rows));
        $membersByProfile = [];
        $memberRows = PackageSchema::query($this->db, 'route_profile_members')
            ->where('tenant_key', $tenant->value)
            ->whereIn('profile_id', $profileIds)
            ->orderBy('position')
            ->get();
        foreach ($memberRows as $member) {
            $membersByProfile[RowValues::colStr($member, 'profile_id')][] = RowValues::colStr($member, 'route_id');
        }

        $profiles = [];
        foreach ($rows as $row) {
            $profiles[] = CatalogRowMapper::profile($row, $membersByProfile[RowValues::colStr($row, 'id')] ?? []);
        }

        return $profiles;
    }

    /**
     * @param  list<Uuid>  $ids
     * @return list<string>
     */
    private static function uuidStrings(array $ids): array
    {
        return array_values(array_unique(array_map(static fn (Uuid $id): string => $id->value, $ids)));
    }

    private function row(string $table, TenantKey $tenant, Uuid $id): ?object
    {
        return PackageSchema::query($this->db, $table)->where('tenant_key', $tenant->value)->where('id', $id->value)->first();
    }
}

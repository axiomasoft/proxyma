<?php

declare(strict_types=1);

namespace Proxyma\Filament;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Pagination\Paginator;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Api;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Application\Authorization\CatalogAccess;
use Proxyma\Application\Catalog\CatalogStorageFailure;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantContext;
use Proxyma\Filament\Contracts\CatalogExtension;
use Proxyma\Filament\Internal\FilamentValue;
use Proxyma\Infrastructure\Audit\CatalogAudit;
use Proxyma\Infrastructure\Database\PackageSchema;

#[Api(since: '1.0')]
class CatalogBrowser
{
    public const CollectionId = '00000000-0000-4000-8000-000000000000';

    public function __construct(private Connection $db, private CatalogAccess $access,
        private CatalogQueries $queries, private TenantContextResolver $tenants,
        private bool $recordReadAudit = true) {}

    public function authorize(string $kind): void
    {
        $this->access->authorize($this->tenants->resolve()->tenant, "catalog.{$kind}.list", new Uuid(self::CollectionId));
    }

    /** @return Paginator<int, array<string, mixed>> */
    public function page(string $kind, int $page = 1, string $search = '', bool $selectable = false, int $perPage = 25): Paginator
    {
        $this->authorize($kind);
        [$table, $column, $columns] = match ($kind) {
            'endpoint' => ['endpoints', 'host', ['id', 'protocol', 'host', 'port', 'credential_ref', 'credential_version', 'revision']],
            'route' => ['routes', 'route_key', ['id', 'tenant_key', 'route_key', 'kind', 'endpoint_id', 'enabled', 'egress_key', 'conservative_pool', 'independence_group', 'revision']],
            'profile' => ['route_profiles', 'profile_key', ['id', 'profile_key', 'strategy_key', 'revision']],
            default => throw new InvalidArgumentException('Unknown catalog section.'),
        };
        $tenant = $this->tenants->resolve()->tenant;
        $tables = PackageSchema::tables($this->db);
        try {
            $query = $this->db->table($tables[$table])->whereNull('retired_at')->where(function (Builder $query) use ($kind, $selectable, $tenant, $tables): void {
                $query->where('tenant_key', $tenant->value);
                if ($kind === 'route' && $selectable) {
                    $query->orWhere(function (Builder $shared) use ($tenant, $tables): void {
                        $shared->whereIn('id', $this->db->table($tables['shared_route_grants'])->select('route_id')
                            ->where('consumer_tenant_key', $tenant->value)->whereNull('retired_at'))
                            ->where(function (Builder $endpoint) use ($tables): void {
                                $endpoint->whereNull('endpoint_id')->orWhereExists(function (Builder $exists) use ($tables): void {
                                    $exists->selectRaw('1')->from($tables['endpoints'].' as ep')
                                        ->whereColumn('ep.id', $tables['routes'].'.endpoint_id')
                                        ->whereColumn('ep.tenant_key', $tables['routes'].'.tenant_key')
                                        ->whereNull('ep.retired_at');
                                });
                            });
                    });
                }
            });
            if ($search !== '') {
                $query->where($column, 'like', '%'.substr($search, 0, 128).'%');
            }
            $perPage = max(1, min(100, $perPage));
            $paginator = $query->orderBy('id')->simplePaginate($perPage, $columns, 'catalogPage', max(1, min(100000, $page)));
            if (! $paginator instanceof Paginator) {
                throw new LogicException('Expected Paginator instance.');
            }

            /** @var list<array{0: Uuid, 1: object}> $authorizedRows */
            $authorizedRows = [];
            /** @var list<array{table: string, id: Uuid, ability: string, context: TenantContext, revision: int}> $auditEvents */
            $auditEvents = [];
            foreach ($paginator->items() as $row) {
                if (! is_object($row)) {
                    continue;
                }
                $id = new Uuid(FilamentValue::colStr($row, 'id'));
                try {
                    $readContext = $this->access->authorize($tenant, "catalog.{$kind}.read", $id);
                    if ($selectable) {
                        $this->access->authorize($tenant, "catalog.{$kind}.select", $id);
                    }
                } catch (AuthorizationDenied) {
                    continue;
                }
                $authorizedRows[] = [$id, $row];
                $auditEvents[] = [
                    'table' => $table,
                    'id' => $id,
                    'ability' => "catalog.{$kind}.read",
                    'context' => $readContext,
                    'revision' => FilamentValue::colInt($row, 'revision'),
                ];
            }

            /** @var array<string, string> $endpointLabels */
            $endpointLabels = [];
            if ($kind === 'route' && $authorizedRows !== []) {
                $endpointIds = [];
                foreach ($authorizedRows as [, $row]) {
                    $epId = FilamentValue::colNullableStr($row, 'endpoint_id');
                    if ($epId !== null && FilamentValue::colStr($row, 'tenant_key') === $tenant->value) {
                        $endpointIds[$epId] = $epId;
                    }
                }
                if ($endpointIds !== []) {
                    $endpointRows = $this->db->table($tables['endpoints'])
                        ->where('tenant_key', $tenant->value)
                        ->whereIn('id', array_values($endpointIds))
                        ->get(['id', 'host', 'port', 'revision']);
                    foreach ($endpointRows as $endpointRow) {
                        $epId = FilamentValue::colStr($endpointRow, 'id');
                        $epUuid = new Uuid($epId);
                        try {
                            $epContext = $this->access->authorize($tenant, 'catalog.endpoint.read', $epUuid);
                        } catch (AuthorizationDenied) {
                            continue;
                        }
                        $endpointLabels[$epId] = FilamentValue::colStr($endpointRow, 'host').':'.FilamentValue::colInt($endpointRow, 'port');
                        $auditEvents[] = [
                            'table' => 'endpoints',
                            'id' => $epUuid,
                            'ability' => 'catalog.endpoint.read',
                            'context' => $epContext,
                            'revision' => FilamentValue::colInt($endpointRow, 'revision'),
                        ];
                    }
                }
            }

            /** @var array<string, int> $memberCounts */
            $memberCounts = [];
            if ($kind === 'profile' && $authorizedRows !== []) {
                $profileIds = array_map(static fn (array $entry): string => $entry[0]->value, $authorizedRows);
                $countRows = $this->db->table($tables['route_profile_members'])
                    ->where('tenant_key', $tenant->value)
                    ->whereIn('profile_id', $profileIds)
                    ->groupBy('profile_id')
                    ->selectRaw('profile_id, count(*) as member_count')
                    ->get();
                foreach ($countRows as $countRow) {
                    $memberCounts[FilamentValue::colStr($countRow, 'profile_id')] = FilamentValue::colInt($countRow, 'member_count');
                }
            }

            if ($auditEvents !== [] && $this->recordReadAudit) {
                new CatalogAudit($this->db, $this->recordReadAudit)->readBatch($auditEvents);
            }
        } catch (QueryException) {
            throw new CatalogStorageFailure;
        }

        $records = [];
        foreach ($authorizedRows as [$id, $row]) {
            $revision = FilamentValue::colInt($row, 'revision');
            if ($kind === 'endpoint') {
                $protocol = FilamentValue::colStr($row, 'protocol');
                $host = FilamentValue::colStr($row, 'host');
                $port = FilamentValue::colInt($row, 'port');
                $hasCredentials = FilamentValue::colNullableStr($row, 'credential_ref') !== null;
                $item = [
                    'id' => $id->value,
                    'label' => "{$protocol}://{$host}:{$port}",
                    'revision' => $revision,
                    'protocol' => $protocol,
                    'host' => $host,
                    'port' => $port,
                    'has_credentials' => $hasCredentials,
                    'credential_version' => $hasCredentials ? FilamentValue::colNullableInt($row, 'credential_version') : null,
                ];
            } elseif ($kind === 'route') {
                $routeKey = FilamentValue::colStr($row, 'route_key');
                $routeKind = FilamentValue::colStr($row, 'kind');
                $endpointId = FilamentValue::colNullableStr($row, 'endpoint_id');
                $item = [
                    'id' => $id->value,
                    'label' => $routeKey.($routeKind === 'direct' ? ' — прямой' : ''),
                    'revision' => $revision,
                    'route_key' => $routeKey,
                    'kind' => $routeKind,
                    'endpoint_id' => $endpointId,
                    'endpoint_label' => $endpointId === null ? null : ($endpointLabels[$endpointId] ?? null),
                    'enabled' => FilamentValue::bool(FilamentValue::col($row, 'enabled')),
                    'egress_key' => FilamentValue::colStr($row, 'egress_key'),
                    'conservative_pool' => FilamentValue::bool(FilamentValue::col($row, 'conservative_pool')),
                    'independence_group' => FilamentValue::colNullableStr($row, 'independence_group'),
                ];
            } else {
                $profileKey = FilamentValue::colStr($row, 'profile_key');
                $memberCount = $memberCounts[$id->value] ?? 0;
                $isEmpty = $memberCount === 0;
                $item = [
                    'id' => $id->value,
                    'label' => $profileKey.($isEmpty ? ' — отправка запрещена' : ''),
                    'revision' => $revision,
                    'profile_key' => $profileKey,
                    'strategy_key' => FilamentValue::colStr($row, 'strategy_key'),
                    'member_count' => $memberCount,
                    'is_empty' => $isEmpty,
                ];
            }
            $records[] = $item;
        }

        if ($records !== [] && app()->bound(CatalogExtension::class)) {
            $ids = array_map(static fn (array $record): string => FilamentValue::str($record['id']), $records);
            $extras = app(CatalogExtension::class)->extraRowData($kind, $ids);
            foreach ($records as $index => $record) {
                $extra = $extras[FilamentValue::str($record['id'])] ?? null;
                if (is_array($extra)) {
                    $records[$index] = array_merge($record, $extra);
                }
            }
        }

        /** @var Paginator<int, array<string, mixed>> $typedPaginator */
        $typedPaginator = $paginator->setCollection(collect($records));

        return $typedPaginator;
    }

    /** @return array<string, string> */
    public function options(string $kind, string $search = ''): array
    {
        $options = [];
        foreach ($this->page($kind, search: $search, selectable: $kind === 'route')->items() as $item) {
            $options[FilamentValue::str($item['id'])] = FilamentValue::str($item['label']);
        }

        return $options;
    }

    public function optionLabel(string $kind, string $id): ?string
    {
        $tenant = $this->tenants->resolve()->tenant;
        $uuid = new Uuid($id);
        try {
            if ($kind === 'route') {
                $this->access->authorize($tenant, 'catalog.route.select', $uuid);
                $value = $this->queries->findRoute($tenant, $uuid);

                return $value?->routeKey;
            }

            $value = $this->queries->findEndpoint($tenant, $uuid);

            return $value === null ? null : "{$value->host}:{$value->port}";
        } catch (AuthorizationDenied) {
            return null;
        }
    }
}

<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Packman\PackmanServiceProvider;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Testkit\PackageTestCase;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Contracts\Authorization\Authorizer;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Contracts\Execution\AttemptProofQueries;
use Proxyma\Contracts\Health\DiagnosticsQueries;
use Proxyma\Diagnostics\LazyDiagnosticsQueries;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Health\CircuitState;
use Proxyma\Domain\Health\HealthSnapshot;
use Proxyma\Domain\Policy\TenantContext;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\DatabaseAttemptProofQueries;
use Proxyma\Infrastructure\Database\PackageSchema;
use Proxyma\Laravel\ProxymaServiceProvider;

abstract class V110QueryContractsTestCase extends PackageTestCase
{
    protected function getPackageProviders($app): array
    {
        return [
            PackmanServiceProvider::class,
            SchemaServiceProvider::class,
            PluginsServiceProvider::class,
            PanelsServiceProvider::class,
            ProxymaServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.default', 'pgsql');
        $app['config']->set('database.connections.sqlite', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $app['config']->set('proxyma.connection', 'sqlite');
        $app['config']->set('proxyma.table_prefix', 'pxm_');
    }
}

uses(V110QueryContractsTestCase::class);

function createV110SqliteSchema(Connection $db): void
{
    $schema = $db->getSchemaBuilder();

    $schema->create('pxm_endpoints', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('tenant_key');
        $table->string('protocol');
        $table->string('host');
        $table->integer('port');
        $table->string('credential_ref')->nullable();
        $table->integer('credential_version')->nullable();
        $table->integer('revision')->default(1);
        $table->string('retired_at')->nullable();
    });

    $schema->create('pxm_routes', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('tenant_key');
        $table->string('route_key');
        $table->string('kind');
        $table->string('endpoint_id')->nullable();
        $table->boolean('enabled')->default(true);
        $table->string('egress_key');
        $table->boolean('conservative_pool')->default(false);
        $table->string('independence_group')->nullable();
        $table->boolean('shared_grant')->default(false);
        $table->integer('revision')->default(1);
        $table->string('retired_at')->nullable();
    });

    $schema->create('pxm_route_profiles', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('tenant_key');
        $table->string('profile_key');
        $table->string('strategy_key');
        $table->integer('revision')->default(1);
        $table->string('retired_at')->nullable();
    });

    $schema->create('pxm_route_profile_members', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('tenant_key');
        $table->string('profile_id');
        $table->string('route_id');
        $table->string('route_owner_tenant_key');
        $table->string('shared_grant_id')->nullable();
        $table->integer('position');
    });

    $schema->create('pxm_shared_route_grants', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('tenant_key');
        $table->string('consumer_tenant_key');
        $table->string('route_id');
        $table->integer('revision')->default(1);
        $table->string('retired_at')->nullable();
    });

    $schema->create('pxm_audit_events', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('tenant_key');
    });

    $schema->create('pxm_route_health', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('tenant_key');
        $table->string('route_id');
        $table->string('state')->default('unknown');
        $table->integer('health_epoch')->default(1);
        $table->integer('state_version')->default(1);
        $table->integer('consecutive_failures')->default(0);
        $table->integer('recent_openings')->default(0);
        $table->string('reason_code')->nullable();
        $table->string('last_success_at')->nullable();
        $table->string('last_failure_at')->nullable();
        $table->string('open_until')->nullable();
        $table->string('probe_token')->nullable();
        $table->string('probe_until')->nullable();
        $table->string('stable_since')->nullable();
    });

    $schema->create('pxm_permits', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('tenant_key');
        $table->string('operation_id');
        $table->string('state');
        $table->string('authorized_at')->nullable();
        $table->string('claim_id')->nullable();
    });

    $schema->create('pxm_attempts', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('tenant_key');
        $table->string('operation_id');
        $table->string('permit_id');
        $table->string('physical_attempt_id');
        $table->string('status');
        $table->string('authorized_at');
        $table->string('dispatch_outcome')->nullable();
        $table->string('dispatch_refused_at')->nullable();
    });
}

function bindV110Access(mixed $app, TenantKey $tenant, ?callable $allow = null): void
{
    $app->instance(TenantContextResolver::class, new class($tenant) implements TenantContextResolver
    {
        public function __construct(private readonly TenantKey $tenant) {}

        public function resolve(): TenantContext
        {
            return new TenantContext($this->tenant, new ActorRef('service', 'test-runner'));
        }
    });

    $app->instance(Authorizer::class, new class($allow) implements Authorizer
    {
        /** @var (callable(ActorRef, TenantKey, string, Uuid): bool)|null */
        private $allow;

        public function __construct(?callable $allow)
        {
            $this->allow = $allow;
        }

        public function authorize(ActorRef $actor, TenantKey $tenant, string $ability, Uuid $resourceId): void
        {
            if ($this->allow !== null && ! ($this->allow)($actor, $tenant, $ability, $resourceId)) {
                throw new AuthorizationDenied;
            }
        }
    });
}

it('implements all 7 new CatalogQueries methods with sentinel auth, batch hydration, and zero audit spam', function (): void {
    $db = $this->app['db']->connection('sqlite');
    createV110SqliteSchema($db);

    $tenant = new TenantKey('acme');
    $otherTenant = new TenantKey('other');
    $checks = [];
    bindV110Access($this->app, $tenant, static function (ActorRef $actor, TenantKey $t, string $ability, Uuid $id) use (&$checks): bool {
        $checks[] = [$ability, $id->value];

        return true;
    });

    $ep1 = Uuid::random()->value;
    $ep2 = Uuid::random()->value;
    $epRetired = Uuid::random()->value;
    $epOther = Uuid::random()->value;

    $db->table('pxm_endpoints')->insert([
        ['id' => $ep1, 'tenant_key' => 'acme', 'protocol' => 'https', 'host' => 'p1.example.test', 'port' => 8443, 'credential_ref' => 'ref1', 'credential_version' => 4, 'revision' => 3, 'retired_at' => null],
        ['id' => $ep2, 'tenant_key' => 'acme', 'protocol' => 'socks5', 'host' => 'p2.example.test', 'port' => 1080, 'credential_ref' => null, 'credential_version' => null, 'revision' => 2, 'retired_at' => null],
        ['id' => $epRetired, 'tenant_key' => 'acme', 'protocol' => 'http', 'host' => 'old.example.test', 'port' => 8080, 'credential_ref' => null, 'credential_version' => null, 'revision' => 5, 'retired_at' => '2026-12-01T00:00:00Z'],
        ['id' => $epOther, 'tenant_key' => 'other', 'protocol' => 'http', 'host' => 'other.example.test', 'port' => 8080, 'credential_ref' => null, 'credential_version' => null, 'revision' => 9, 'retired_at' => null],
    ]);

    $rProxy1 = Uuid::random()->value;
    $rProxy2 = Uuid::random()->value;
    $rDisabled = Uuid::random()->value;
    $rRetired = Uuid::random()->value;
    $rDirect = Uuid::random()->value;
    $rShared = Uuid::random()->value;
    $epShared = Uuid::random()->value;
    $grantId = Uuid::random()->value;

    $db->table('pxm_endpoints')->insert([
        ['id' => $epShared, 'tenant_key' => 'other', 'protocol' => 'https', 'host' => 'shared.example.test', 'port' => 443, 'credential_ref' => 'sref', 'credential_version' => 7, 'revision' => 6, 'retired_at' => null],
    ]);

    $db->table('pxm_routes')->insert([
        ['id' => $rProxy1, 'tenant_key' => 'acme', 'route_key' => 'r-proxy-1', 'kind' => 'proxy', 'endpoint_id' => $ep1, 'enabled' => true, 'egress_key' => 'eg-1', 'conservative_pool' => false, 'independence_group' => null, 'shared_grant' => false, 'revision' => 2, 'retired_at' => null],
        ['id' => $rProxy2, 'tenant_key' => 'acme', 'route_key' => 'r-proxy-2', 'kind' => 'proxy', 'endpoint_id' => $ep2, 'enabled' => true, 'egress_key' => 'eg-2', 'conservative_pool' => false, 'independence_group' => null, 'shared_grant' => false, 'revision' => 1, 'retired_at' => null],
        ['id' => $rDisabled, 'tenant_key' => 'acme', 'route_key' => 'r-disabled', 'kind' => 'proxy', 'endpoint_id' => $ep1, 'enabled' => false, 'egress_key' => 'eg-3', 'conservative_pool' => false, 'independence_group' => null, 'shared_grant' => false, 'revision' => 1, 'retired_at' => null],
        ['id' => $rRetired, 'tenant_key' => 'acme', 'route_key' => 'r-retired', 'kind' => 'proxy', 'endpoint_id' => $ep1, 'enabled' => true, 'egress_key' => 'eg-4', 'conservative_pool' => false, 'independence_group' => null, 'shared_grant' => false, 'revision' => 2, 'retired_at' => '2026-12-01T00:00:00Z'],
        ['id' => $rDirect, 'tenant_key' => 'acme', 'route_key' => 'r-direct', 'kind' => 'direct', 'endpoint_id' => null, 'enabled' => true, 'egress_key' => 'eg-direct', 'conservative_pool' => false, 'independence_group' => null, 'shared_grant' => false, 'revision' => 1, 'retired_at' => null],
        ['id' => $rShared, 'tenant_key' => 'other', 'route_key' => 'r-shared', 'kind' => 'proxy', 'endpoint_id' => $epShared, 'enabled' => true, 'egress_key' => 'eg-shared', 'conservative_pool' => false, 'independence_group' => null, 'shared_grant' => true, 'revision' => 4, 'retired_at' => null],
    ]);

    $db->table('pxm_shared_route_grants')->insert([
        ['id' => $grantId, 'tenant_key' => 'other', 'consumer_tenant_key' => 'acme', 'route_id' => $rShared, 'revision' => 2, 'retired_at' => null],
    ]);

    $pActive1 = Uuid::random()->value;
    $pActive2 = Uuid::random()->value;
    $pRetired = Uuid::random()->value;
    $db->table('pxm_route_profiles')->insert([
        ['id' => $pActive1, 'tenant_key' => 'acme', 'profile_key' => 'pool-alpha', 'strategy_key' => 'uniform_random', 'revision' => 3, 'retired_at' => null],
        ['id' => $pActive2, 'tenant_key' => 'acme', 'profile_key' => 'pool-beta', 'strategy_key' => 'uniform_random', 'revision' => 1, 'retired_at' => null],
        ['id' => $pRetired, 'tenant_key' => 'acme', 'profile_key' => 'pool-retired', 'strategy_key' => 'uniform_random', 'revision' => 2, 'retired_at' => '2026-12-01T00:00:00Z'],
    ]);

    $db->table('pxm_route_profile_members')->insert([
        ['id' => Uuid::random()->value, 'tenant_key' => 'acme', 'profile_id' => $pActive1, 'route_id' => $rProxy1, 'route_owner_tenant_key' => 'acme', 'shared_grant_id' => null, 'position' => 0],
        ['id' => Uuid::random()->value, 'tenant_key' => 'acme', 'profile_id' => $pActive1, 'route_id' => $rShared, 'route_owner_tenant_key' => 'other', 'shared_grant_id' => $grantId, 'position' => 1],
        ['id' => Uuid::random()->value, 'tenant_key' => 'acme', 'profile_id' => $pActive2, 'route_id' => $rDirect, 'route_owner_tenant_key' => 'acme', 'shared_grant_id' => null, 'position' => 0],
        ['id' => Uuid::random()->value, 'tenant_key' => 'acme', 'profile_id' => $pRetired, 'route_id' => $rProxy1, 'route_owner_tenant_key' => 'acme', 'shared_grant_id' => null, 'position' => 0],
    ]);

    $queries = $this->app->make(CatalogQueries::class);
    $sentinel = '00000000-0000-0000-0000-000000000001';

    $byKey = $queries->findProfileByKey($tenant, 'pool-alpha');
    expect($byKey)->not->toBeNull()
        ->and($byKey->id->value)->toBe($pActive1)
        ->and(array_map(static fn (Uuid $id): string => $id->value, $byKey->memberRouteIds))->toBe([$rProxy1, $rShared])
        ->and($queries->findProfileByKey($tenant, 'pool-retired'))->toBeNull()
        ->and($queries->findProfileByKey($tenant, 'missing'))->toBeNull();

    $profilesForOwned = $queries->profilesForRoute($tenant, new Uuid($rProxy1));
    expect(array_map(static fn ($p): string => $p->profileKey, $profilesForOwned))->toBe(['pool-alpha']);

    $profilesForShared = $queries->profilesForRoute($tenant, new Uuid($rShared));
    expect(array_map(static fn ($p): string => $p->profileKey, $profilesForShared))->toBe(['pool-alpha']);

    $forEp1 = $queries->routesForEndpoint($tenant, new Uuid($ep1));
    expect(array_map(static fn ($r): string => $r->routeKey, $forEp1))->toBe(['r-disabled', 'r-proxy-1'])
        ->and($forEp1[0]->credentialVersion)->toBe(4)
        ->and($forEp1[0]->endpointRevision)->toBe(3);

    $batchedRoutes = $queries->routesForEndpoints($tenant, [new Uuid($ep1), new Uuid($ep2), new Uuid($epOther)]);
    expect(array_keys($batchedRoutes))->toEqualCanonicalizing([$ep1, $ep2])
        ->and(array_map(static fn ($r): string => $r->routeKey, $batchedRoutes[$ep1]))->toBe(['r-disabled', 'r-proxy-1'])
        ->and(array_map(static fn ($r): string => $r->routeKey, $batchedRoutes[$ep2]))->toBe(['r-proxy-2'])
        ->and($batchedRoutes[$ep2][0]->credentialVersion)->toBe(1)
        ->and($batchedRoutes[$ep2][0]->endpointRevision)->toBe(2)
        ->and($queries->routesForEndpoints($tenant, []))->toBe([]);

    $activeProfiles = $queries->listActiveProfiles($tenant);
    expect(array_map(static fn ($p): string => $p->profileKey, $activeProfiles))->toBe(['pool-alpha', 'pool-beta']);

    $activeRoutes = $queries->listActiveRoutes($tenant);
    expect(array_map(static fn ($r): string => $r->routeKey, $activeRoutes))->toBe(['r-direct', 'r-proxy-1', 'r-proxy-2', 'r-shared'])
        ->and($activeRoutes[3]->accessGrant?->id->value)->toBe($grantId)
        ->and($activeRoutes[3]->credentialVersion)->toBe(7)
        ->and($activeRoutes[3]->endpointRevision)->toBe(6);

    $directOnly = $queries->listActiveRoutes($tenant, RouteKind::Direct);
    expect(array_map(static fn ($r): string => $r->routeKey, $directOnly))->toBe(['r-direct']);

    $proxyOnly = $queries->listActiveRoutes($tenant, RouteKind::Proxy);
    expect(array_map(static fn ($r): string => $r->routeKey, $proxyOnly))->toBe(['r-proxy-1', 'r-proxy-2', 'r-shared']);

    $endpointsMap = $queries->findEndpointsByIds($tenant, [new Uuid($ep1), new Uuid($epRetired), new Uuid($epOther), Uuid::random()]);
    expect(array_keys($endpointsMap))->toEqualCanonicalizing([$ep1, $epRetired])
        ->and($endpointsMap[$epRetired]->isRetired())->toBeTrue()
        ->and($endpointsMap[$ep1]->credential?->version)->toBe(4)
        ->and($queries->findEndpointsByIds($tenant, []))->toBe([]);

    expect($db->table('pxm_audit_events')->count())->toBe(0)
        ->and($checks)->toContain(['catalog.profile.read', $sentinel])
        ->and($checks)->toContain(['catalog.profile.list', $sentinel])
        ->and($checks)->toContain(['catalog.route.list', $sentinel])
        ->and($checks)->toContain(['catalog.endpoint.read', $sentinel]);

    expect(static fn (): ?object => $queries->findProfileByKey($otherTenant, 'pool-alpha'))->toThrow(AuthorizationDenied::class);
    bindV110Access($this->app, $tenant, static fn (): bool => false);
    expect(static fn (): array => $queries->routesForEndpoints($tenant, []))->toThrow(AuthorizationDenied::class)
        ->and(static fn (): array => $queries->findEndpointsByIds($tenant, []))->toThrow(AuthorizationDenied::class);
});

it('runs DiagnosticsQueries::inspectRoutesHealth and LazyDiagnosticsQueries inside active SQL transactions', function (): void {
    $db = $this->app['db']->connection('sqlite');
    createV110SqliteSchema($db);

    $tenant = new TenantKey('acme');
    bindV110Access($this->app, $tenant);

    $route1 = Uuid::random();
    $route2 = Uuid::random();
    $routeForeign = Uuid::random();
    $health1 = Uuid::random();
    $probeToken = Uuid::random();

    $db->table('pxm_route_health')->insert([
        [
            'id' => $health1->value,
            'tenant_key' => 'acme',
            'route_id' => $route1->value,
            'state' => 'open',
            'health_epoch' => 3,
            'state_version' => 7,
            'consecutive_failures' => 4,
            'recent_openings' => 2,
            'reason_code' => 'proxy_connect',
            'last_success_at' => '2026-12-10T01:00:00Z',
            'last_failure_at' => '2026-12-10T02:00:00Z',
            'open_until' => '2026-12-10T02:30:00Z',
            'probe_token' => $probeToken->value,
            'probe_until' => '2026-12-10T02:35:00Z',
            'stable_since' => null,
        ],
        [
            'id' => Uuid::random()->value,
            'tenant_key' => 'other',
            'route_id' => $routeForeign->value,
            'state' => 'closed',
            'health_epoch' => 1,
            'state_version' => 1,
            'consecutive_failures' => 0,
            'recent_openings' => 0,
            'reason_code' => null,
            'last_success_at' => null,
            'last_failure_at' => null,
            'open_until' => null,
            'probe_token' => null,
            'probe_until' => null,
            'stable_since' => null,
        ],
    ]);

    $diagnostics = $this->app->make(DiagnosticsQueries::class);
    $lazy = new LazyDiagnosticsQueries(static fn (): DiagnosticsQueries => $diagnostics);

    $result = $db->transaction(static function () use ($lazy, $tenant, $route1, $route2, $routeForeign): array {
        return $lazy->inspectRoutesHealth($tenant, [$route1, $route2, $routeForeign, $route1]);
    });

    expect(array_keys($result))->toBe([$route1->value])
        ->and($result[$route1->value])->toBeInstanceOf(HealthSnapshot::class)
        ->and($result[$route1->value]->id->value)->toBe($health1->value)
        ->and($result[$route1->value]->state)->toBe(CircuitState::Open)
        ->and($result[$route1->value]->healthEpoch)->toBe(3)
        ->and($result[$route1->value]->stateVersion)->toBe(7)
        ->and($result[$route1->value]->probeToken?->value)->toBe($probeToken->value)
        ->and($lazy->inspectRoutesHealth($tenant, []))->toBe([]);

    bindV110Access($this->app, $tenant, static fn (ActorRef $a, TenantKey $t, string $ability): bool => $ability !== 'catalog.route.read');
    expect(static fn (): array => $diagnostics->inspectRoutesHealth($tenant, [$route1]))->toThrow(AuthorizationDenied::class)
        ->and(static fn (): array => $diagnostics->inspectRoutesHealth($tenant, []))->toThrow(AuthorizationDenied::class);
});

it('verifies AttemptProofQueries DI binding and transaction-safe fail-closed proofs', function (): void {
    $db = $this->app['db']->connection('sqlite');
    createV110SqliteSchema($db);

    $queries = $this->app->make(AttemptProofQueries::class);
    expect($queries)->toBeInstanceOf(DatabaseAttemptProofQueries::class);

    $tenant = new TenantKey('acme');
    $otherTenant = new TenantKey('other');
    $opId = Uuid::random();
    $attemptRefused = Uuid::random();
    $attemptUnknown = Uuid::random();
    $permitReserved = Uuid::random();
    $permitAuthorized = Uuid::random();
    $permitClaimedOnly = Uuid::random();

    $db->table('pxm_permits')->insert([
        ['id' => $permitReserved->value, 'tenant_key' => 'acme', 'operation_id' => $opId->value, 'state' => 'reserved', 'authorized_at' => null, 'claim_id' => null],
        ['id' => $permitAuthorized->value, 'tenant_key' => 'acme', 'operation_id' => $opId->value, 'state' => 'authorized', 'authorized_at' => '2026-12-10T00:00:00Z', 'claim_id' => Uuid::random()->value],
        ['id' => $permitClaimedOnly->value, 'tenant_key' => 'acme', 'operation_id' => $opId->value, 'state' => 'reserved', 'authorized_at' => null, 'claim_id' => Uuid::random()->value],
    ]);

    $db->table('pxm_attempts')->insert([
        ['id' => Uuid::random()->value, 'tenant_key' => 'acme', 'operation_id' => $opId->value, 'permit_id' => $permitAuthorized->value, 'physical_attempt_id' => $attemptRefused->value, 'status' => 'unknown_after_authorization', 'authorized_at' => '2026-12-10T00:00:00Z', 'dispatch_outcome' => 'not_dispatched', 'dispatch_refused_at' => '2026-12-10T00:00:01Z'],
        ['id' => Uuid::random()->value, 'tenant_key' => 'acme', 'operation_id' => $opId->value, 'permit_id' => $permitAuthorized->value, 'physical_attempt_id' => $attemptUnknown->value, 'status' => 'authorized', 'authorized_at' => '2026-12-10T00:00:00Z', 'dispatch_outcome' => 'unknown', 'dispatch_refused_at' => null],
    ]);

    $inTx = $db->transaction(static fn (): array => [
        'refused' => $queries->isDispatchRefusedNotSent($tenant, $opId, $attemptRefused),
        'unknown' => $queries->isDispatchRefusedNotSent($tenant, $opId, $attemptUnknown),
        'wrongOp' => $queries->isDispatchRefusedNotSent($tenant, Uuid::random(), $attemptRefused),
        'wrongTenant' => $queries->isDispatchRefusedNotSent($otherTenant, $opId, $attemptRefused),
        'hasRefused' => $queries->hasAuthorizedAttempt($tenant, $attemptRefused),
        'hasUnknown' => $queries->hasAuthorizedAttempt($tenant, $attemptUnknown),
        'hasMissing' => $queries->hasAuthorizedAttempt($tenant, Uuid::random()),
        'hasOtherTenant' => $queries->hasAuthorizedAttempt($otherTenant, $attemptRefused),
        'reserved' => $queries->isPermitReservedUnclaimed($tenant, $permitReserved),
        'authorized' => $queries->isPermitReservedUnclaimed($tenant, $permitAuthorized),
        'claimed' => $queries->isPermitReservedUnclaimed($tenant, $permitClaimedOnly),
        'reservedOtherTenant' => $queries->isPermitReservedUnclaimed($otherTenant, $permitReserved),
    ]);

    expect($inTx)->toBe([
        'refused' => true,
        'unknown' => false,
        'wrongOp' => false,
        'wrongTenant' => false,
        'hasRefused' => true,
        'hasUnknown' => true,
        'hasMissing' => false,
        'hasOtherTenant' => false,
        'reserved' => true,
        'authorized' => false,
        'claimed' => false,
        'reservedOtherTenant' => false,
    ]);

    $db->statement('DROP TABLE '.PackageSchema::table('attempts', $db));
    expect($queries->isDispatchRefusedNotSent($tenant, $opId, $attemptRefused))->toBeFalse();
});

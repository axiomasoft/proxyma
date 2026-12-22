<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Packman\Config\Exceptions\InvalidConfiguration;
use Packman\PackmanServiceProvider;
use Packman\Panels\Laravel\PanelsServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Testkit\PackageTestCase;
use Proxyma\Application\Admission\TransactionCoordinator;
use Proxyma\Application\Authorization\CatalogAccess;
use Proxyma\Application\Recovery\RetentionPruner;
use Proxyma\Configuration\AuditOptions;
use Proxyma\Configuration\MaintenanceOptions;
use Proxyma\Configuration\ProxymaOptions;
use Proxyma\Contracts\Authorization\Authorizer;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Domain\Catalog\ActorRef;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantContext;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Audit\CatalogAudit;
use Proxyma\Infrastructure\Database\ReconcileRepository;
use Proxyma\Laravel\ProxymaServiceProvider;

abstract class AuditAndRetentionTestCase extends PackageTestCase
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

uses(AuditAndRetentionTestCase::class);

function createAuditRetentionSqliteSchema(Connection $db): void
{
    $schema = $db->getSchemaBuilder();

    $schema->create('pxm_targets', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('tenant_key');
        $table->string('target_key');
        $table->string('canonical_origin');
        $table->string('destination_policy_key');
        $table->integer('revision')->default(1);
        $table->string('retired_at')->nullable();
    });

    $schema->create('pxm_audit_events', static function (Blueprint $table): void {
        $table->string('id')->nullable();
        $table->string('tenant_key');
        $table->string('actor_type');
        $table->string('actor_id');
        $table->string('reason');
        $table->string('ability');
        $table->string('entity_type');
        $table->string('entity_id');
        $table->string('event_kind')->default('mutation');
        $table->integer('previous_revision');
        $table->integer('revision');
        $table->string('idempotency_key');
        $table->string('command_hash');
        $table->text('result');
    });

    $schema->create('pxm_catalog_command_receipts', static function (Blueprint $table): void {
        $table->string('tenant_key');
        $table->string('audit_event_id');
        $table->string('idempotency_key');
        $table->string('command_hash');
        $table->text('result');
    });
}

it('validates AuditOptions and MaintenanceOptions prune_max_limit with backwards-compatible defaults', function (): void {
    $raw = require dirname(__DIR__, 2).'/config/proxyma.php';
    $options = ProxymaOptions::fromArray($raw, 'proxyma');

    expect($options->audit->recordReads)->toBeTrue()
        ->and($options->maintenance->batchSize)->toBe(32)
        ->and($options->maintenance->pruneMaxLimit)->toBe(1000);

    expect(AuditOptions::fromArray(['record_reads' => false])->recordReads)->toBeFalse();
    expect(fn (): AuditOptions => AuditOptions::fromArray(['record_reads' => 'false']))
        ->toThrow(InvalidConfiguration::class, 'record_reads');
    expect(fn (): AuditOptions => AuditOptions::fromArray(['unknown' => true]))
        ->toThrow(InvalidConfiguration::class);

    expect(MaintenanceOptions::fromArray(['prune_max_limit' => 250])->pruneMaxLimit)->toBe(250);
    expect(MaintenanceOptions::fromArray(['prune_max_limit' => 1])->pruneMaxLimit)->toBe(1);
    expect(MaintenanceOptions::fromArray(['prune_max_limit' => 1000])->pruneMaxLimit)->toBe(1000);

    foreach ([0, -1, 1001, '250'] as $invalid) {
        expect(fn (): MaintenanceOptions => MaintenanceOptions::fromArray(['prune_max_limit' => $invalid]))
            ->toThrow(InvalidConfiguration::class, 'prune_max_limit');
    }
});

it('suppresses read and readBatch audit events when recordReads is false while keeping mutation audits', function (): void {
    $db = $this->app['db']->connection('sqlite');
    createAuditRetentionSqliteSchema($db);

    $tenant = new TenantKey('acme');
    $actor = new ActorRef('operator', 'op-1');
    $context = new TenantContext($tenant, $actor);
    $id = Uuid::random();

    $defaultAudit = new CatalogAudit($db);
    $defaultAudit->read('targets', $id, 'catalog.target.read', $context, 1);
    $defaultAudit->readBatch([
        ['table' => 'targets', 'id' => $id, 'ability' => 'catalog.target.read', 'context' => $context, 'revision' => 1],
    ]);

    expect($db->table('pxm_audit_events')->where('event_kind', 'read')->count())->toBe(2);

    $quietAudit = new CatalogAudit($db, recordReads: false);
    $quietAudit->read('targets', $id, 'catalog.target.read', $context, 1);
    $quietAudit->readBatch([
        ['table' => 'targets', 'id' => $id, 'ability' => 'catalog.target.read', 'context' => $context, 'revision' => 1],
        ['table' => 'targets', 'id' => Uuid::random(), 'ability' => 'catalog.target.read', 'context' => $context, 'revision' => 2],
    ]);

    expect($db->table('pxm_audit_events')->where('event_kind', 'read')->count())->toBe(2);

    $mutationActor = new CatalogMutationActor($actor, 'create target', 0, 'idem-key-1');
    $result = (object) [
        'id' => $id->value,
        'tenant_key' => $tenant->value,
        'target_key' => 'example',
        'canonical_origin' => 'https://example.test:443',
        'destination_policy_key' => 'default',
        'revision' => 1,
        'retired_at' => null,
    ];
    $quietAudit->mutation('targets', $tenant, $id, 'catalog.target.upsert', $mutationActor, str_repeat('a', 64), null, $result, ['target_key']);

    expect($db->table('pxm_audit_events')->where('event_kind', 'mutation')->count())->toBe(1)
        ->and($db->table('pxm_catalog_command_receipts')->count())->toBe(1);
});

it('wires proxyma.audit.record_reads into DatabaseCatalogQueries', function (): void {
    $db = $this->app['db']->connection('sqlite');
    createAuditRetentionSqliteSchema($db);

    $tenant = new TenantKey('acme');
    $targetId = Uuid::random();
    $context = new TenantContext($tenant, new ActorRef('system', 'worker'));

    $db->table('pxm_targets')->insert([
        'id' => $targetId->value,
        'tenant_key' => $tenant->value,
        'target_key' => 'example',
        'canonical_origin' => 'https://example.test:443',
        'destination_policy_key' => 'default',
        'revision' => 1,
        'retired_at' => null,
    ]);

    $this->app->bind(TenantContextResolver::class, fn (): TenantContextResolver => new class($context) implements TenantContextResolver
    {
        public function __construct(private TenantContext $context) {}

        public function resolve(): TenantContext
        {
            return $this->context;
        }
    });
    $this->app->bind(Authorizer::class, fn (): Authorizer => new class implements Authorizer
    {
        public function authorize(ActorRef $actor, TenantKey $tenant, string $ability, Uuid $resourceId): void {}
    });

    $this->app['config']->set('proxyma.audit.record_reads', false);
    $this->app->forgetInstance(ProxymaOptions::class);
    $this->app->forgetInstance(CatalogQueries::class);

    $target = $this->app->make(CatalogQueries::class)->findTarget($tenant, $targetId);
    expect($target)->not->toBeNull()
        ->and($db->table('pxm_audit_events')->count())->toBe(0);

    $this->app['config']->set('proxyma.audit.record_reads', true);
    $this->app->forgetInstance(ProxymaOptions::class);
    $this->app->forgetInstance(CatalogQueries::class);

    $this->app->make(CatalogQueries::class)->findTarget($tenant, $targetId);
    expect($db->table('pxm_audit_events')->where('event_kind', 'read')->count())->toBe(1);
});

it('validates RetentionPruner maxLimit bounds up to 1000', function (): void {
    $transactions = $this->app->make(TransactionCoordinator::class);
    $repository = $this->app->make(ReconcileRepository::class);
    $access = $this->app->make(CatalogAccess::class);

    expect(fn (): RetentionPruner => new RetentionPruner($transactions, $repository, $access, maxLimit: 0))
        ->toThrow(InvalidArgumentException::class, '1 and 1000');
    expect(fn (): RetentionPruner => new RetentionPruner($transactions, $repository, $access, maxLimit: 1001))
        ->toThrow(InvalidArgumentException::class, '1 and 1000');

    $tenant = new TenantKey('acme');
    $defaultPruner = new RetentionPruner($transactions, $repository, $access);
    expect(fn (): int => $defaultPruner->prune($tenant, limit: 1001))
        ->toThrow(InvalidArgumentException::class, '1..1000');

    $cappedPruner = new RetentionPruner($transactions, $repository, $access, maxLimit: 120);
    expect(fn (): int => $cappedPruner->prune($tenant, limit: 121))
        ->toThrow(InvalidArgumentException::class, '1..120');

    // limit=100 passes validation (fails later at transaction/auth check rather than limit guard).
    expect(fn (): int => $cappedPruner->prune($tenant, limit: 100))
        ->not->toThrow(InvalidArgumentException::class, '1..120');
});

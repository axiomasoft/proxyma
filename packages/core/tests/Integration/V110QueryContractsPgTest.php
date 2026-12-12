<?php

declare(strict_types=1);

use Proxyma\Application\Admission\ClaimSend;
use Proxyma\Application\Admission\TransactionCoordinator;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Contracts\Execution\AttemptProofQueries;
use Proxyma\Contracts\Health\DiagnosticsQueries;
use Proxyma\Diagnostics\LazyDiagnosticsQueries;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Catalog\UpsertEndpointCommand;
use Proxyma\Domain\Catalog\UpsertRouteCommand;
use Proxyma\Domain\Catalog\UpsertRouteProfileCommand;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Health\HealthSnapshot;
use Proxyma\Tests\Support\CatalogTestCase;
use Proxyma\Tests\Support\ClaimFixtures;
use Proxyma\Tests\Support\DemandFixtures;
use Proxyma\Tests\Support\PhysicalFixtures;
use Proxyma\Tests\Support\QuotaFixtures;
use Proxyma\Tests\Support\ReservationFixtures;

foreach (['CatalogTestCase', 'SelectionFixtures', 'DemandFixtures', 'ReservationFixtures', 'ClaimFixtures', 'QuotaFixtures', 'PhysicalFixtures'] as $file) {
    require_once __DIR__.'/../Support/'.$file.'.php';
}

uses(CatalogTestCase::class, DemandFixtures::class, ReservationFixtures::class, ClaimFixtures::class, QuotaFixtures::class, PhysicalFixtures::class)->group('pg');

beforeEach(function (): void {
    $this->initializePhysicalFixture();
});

afterEach(function (): void {
    $this->socket?->stop();
});

it('executes all 7 CatalogQueries v1.1 methods and inspectRoutesHealth on PostgreSQL 17 without audit spam', function (): void {
    $c = $this->catalog;
    $commands = $this->commands();
    $queries = $this->app->make(CatalogQueries::class);
    $diagnostics = $this->app->make(DiagnosticsQueries::class);
    $lazy = new LazyDiagnosticsQueries(fn (): DiagnosticsQueries => $diagnostics);

    $ep1 = Uuid::random();
    $commands->upsertEndpoint(new UpsertEndpointCommand($ep1, $this->tenant, ProxyProtocol::Http, 'ep1.example.test', 8080, null, $this->actor()));
    $ep2 = Uuid::random();
    $commands->upsertEndpoint(new UpsertEndpointCommand($ep2, $this->tenant, ProxyProtocol::Http, 'ep2.example.test', 8080, null, $this->actor()));
    $r2 = Uuid::random();
    $commands->upsertRoute(new UpsertRouteCommand($r2, $this->tenant, 'proxy-two', RouteKind::Proxy, $ep2, true, EgressIdentity::explicit('nat:two'), null, false, $this->actor()));
    $p2 = Uuid::random();
    $commands->upsertProfile(new UpsertRouteProfileCommand($p2, $this->tenant, 'pool-two', [$c['route'], $r2], 'uniform_random', $this->actor()));

    $auditBefore = $this->table('audit_events')->count();

    expect($queries->findProfileByKey($this->tenant, 'pool-two')?->id->value)->toBe($p2->value)
        ->and($queries->profilesForRoute($this->tenant, $r2))->toHaveCount(1)
        ->and($queries->routesForEndpoint($this->tenant, $ep2))->toHaveCount(1)
        ->and(array_keys($queries->routesForEndpoints($this->tenant, [$ep2])))->toBe([$ep2->value])
        ->and(array_map(static fn ($p): string => $p->profileKey, $queries->listActiveProfiles($this->tenant)))->toEqualCanonicalizing(['default', 'pool-two'])
        ->and($queries->listActiveRoutes($this->tenant, RouteKind::Proxy))->toHaveCount(1)
        ->and(array_keys($queries->findEndpointsByIds($this->tenant, [$ep1, $ep2])))->toEqualCanonicalizing([$ep1->value, $ep2->value]);

    $healthMap = $this->db->transaction(fn (): array => $lazy->inspectRoutesHealth($this->tenant, [$c['route'], $r2]));
    expect($healthMap)->toHaveKeys([$c['route']->value, $r2->value])
        ->and($healthMap[$r2->value])->toBeInstanceOf(HealthSnapshot::class);

    expect($this->table('audit_events')->count())->toBe($auditBefore);
});

it('verifies AttemptProofQueries against PostgreSQL 17 reserved permits, authorized attempts, and refused dispatch', function (): void {
    $now = hrtime(true);
    $this->transactions = new TransactionCoordinator($this->transactions->scope, static function () use (&$now): int {
        return $now;
    });
    $this->app->instance(TransactionCoordinator::class, $this->transactions);
    $this->app->forgetInstance(ClaimSend::class);
    $this->claims = $this->app->make(ClaimSend::class);

    $proof = $this->app->make(AttemptProofQueries::class);
    [$permit, $input, $wire] = $this->physicalPrepared();

    expect($proof->isPermitReservedUnclaimed($this->tenant, $permit->permitId))->toBeTrue()
        ->and($proof->hasAuthorizedAttempt($this->tenant, $input->request->physicalAttemptId))->toBeFalse()
        ->and($proof->isDispatchRefusedNotSent($this->tenant, $input->request->operationId, $input->request->physicalAttemptId))->toBeFalse();

    $candidate = $this->claims->claim($permit, $input, $wire);
    expect($proof->isPermitReservedUnclaimed($this->tenant, $permit->permitId))->toBeFalse()
        ->and($proof->hasAuthorizedAttempt($this->tenant, $input->request->physicalAttemptId))->toBeTrue()
        ->and($proof->isDispatchRefusedNotSent($this->tenant, $input->request->operationId, $input->request->physicalAttemptId))->toBeFalse();

    $now = $candidate->conservativeLatestStartNs($wire->request->timeouts->totalWithCleanupMarginNs()) + 1;
    expect(fn () => $this->claims->activate($candidate))->toThrow(LogicException::class, 'expired');

    $refused = $this->db->transaction(fn (): bool => $proof->isDispatchRefusedNotSent(
        $this->tenant,
        $input->request->operationId,
        $input->request->physicalAttemptId,
    ));
    expect($refused)->toBeTrue();
});

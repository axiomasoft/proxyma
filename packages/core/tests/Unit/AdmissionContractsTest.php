<?php

declare(strict_types=1);

use Proxyma\Application\Routing\SelectionStrategy;
use Proxyma\Contracts\Routing\RandomIndex;
use Proxyma\Domain\Budget\Gcra;
use Proxyma\Domain\Catalog\EgressIdentity;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Execution\ClaimCandidate;
use Proxyma\Domain\Execution\CommitLatch;
use Proxyma\Domain\Execution\ContentHash;
use Proxyma\Domain\Execution\RouteSelectionContext;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\BudgetConstraint;
use Proxyma\Domain\Policy\BudgetConstraintSet;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Domain\Routing\Candidate;

require_once __DIR__.'/../Support/SelectionFixtures.php';

it('merges a shared proxy pool budget independently of route order and preserves a zero quota', function (): void {
    $pool = EgressIdentity::conservativePool(' Provider-A ');
    $peer = EgressIdentity::conservativePool('provider-a');
    $mandatory = new BudgetConstraint($pool->key, 100, burst: 3, maxInflight: 2, hourLimit: 10);
    $extra = [
        new BudgetConstraint($peer->key, 50, burst: 8, maxInflight: 8, dayLimit: 100),
        new BudgetConstraint($peer->key, 200, burst: 2, maxInflight: 1, hourLimit: 0),
        new BudgetConstraint('origin:files', 10),
    ];

    foreach ([$extra, array_reverse($extra)] as $constraints) {
        $set = BudgetConstraintSet::mergeMandatoryWithContributed([$mandatory], $constraints);
        expect($set->orderedScopeKeys())->toBe(['origin:files', 'pool:provider-a'])
            ->and($set->byScopeKey[$pool->key])->toEqual(new BudgetConstraint(
                'pool:provider-a', 200, burst: 2, maxInflight: 1, mandatory: true, hourLimit: 0, dayLimit: 100,
            ));
    }
});

it('charges weighted requests against the burst and drops expired scheduling debt', function (): void {
    $rate = new Gcra(intervalUs: 100, burst: 3);
    $tat = $rate->advance(null, 1000, cost: 2);
    expect($rate->eligibleAt($tat, 1000))->toBe(1000);
    $tat = $rate->advance($tat, 1000);
    expect($rate->eligibleAt($tat, 1099))->toBe(1100)
        ->and($rate->eligibleAt($tat, 1100))->toBe(1100)
        ->and($rate->advance($tat, 5000))->toBe(5100);
});

it('selects only eligible proxies and prefers a ready budget over a deferred route', function (): void {
    $random = new class implements RandomIndex
    {
        public array $sizes = [];

        public function next(int $upperExclusive): int
        {
            $this->sizes[] = $upperExclusive;

            return 0;
        }
    };
    $select = new SelectionStrategy('budget_aware_random', $random);
    $request = selectionRequest(Uuid::random());
    $context = new RouteSelectionContext;
    $proxy = static function (string $key, bool $ready, array $exclusions = []): Candidate {
        $route = new Route(Uuid::random(), TenantKey::system(), $key, RouteKind::Proxy, Uuid::random(), true,
            EgressIdentity::conservativePool('provider'));

        return new Candidate($route->id, $route, $exclusions, [], [], [], [], $ready, null);
    };
    $excluded = $proxy('excluded', true, ['unhealthy']);
    $waiting = $proxy('waiting', false);
    $ready = $proxy('ready', true);

    expect($select->select([$excluded], $request, $context))->toBeNull()
        ->and($select->select([$waiting, $excluded, $ready], $request, $context))->toBe($ready->route)
        ->and($select->select([$excluded, $waiting], $request, $context))->toBe($waiting->route)
        ->and($random->sizes)->toBe([1, 1]);
});

it('never promotes a savepoint or a rolled back transaction to a committed authorization', function (): void {
    $issue = static function (CommitLatch $latch): ClaimCandidate {
        $now = new DateTimeImmutable('2026-01-01T00:00:00Z');

        return $latch->issueCandidate(Uuid::random(), Uuid::random(), Uuid::random(),
            ContentHash::of('request'), $now, $now->modify('+1 minute'), 1);
    };
    $latch = new CommitLatch('pgsql', 'outer', 100);
    $stale = $issue($latch);
    $latch->onSavepointReleased();
    expect($latch->isCommitted())->toBeFalse()
        ->and(fn () => $stale->consumeForActivation($latch, 0))->toThrow(LogicException::class)
        ->and(fn () => $latch->markOutermostCommitted(1))->toThrow(LogicException::class);

    $latch->markRolledBack();
    expect(fn () => $latch->markOutermostCommitted(0))->toThrow(LogicException::class)
        ->and($latch->isCommitted())->toBeFalse()
        ->and($latch->isRolledBack())->toBeTrue();

    $retry = new CommitLatch('pgsql', 'retry', 100);
    $fresh = $issue($retry);
    $retry->markOutermostCommitted(0);
    expect(fn () => $stale->consumeForActivation($retry, 0))->toThrow(LogicException::class)
        ->and(fn () => $stale->consumeForActivation($latch, 0))->toThrow(LogicException::class)
        ->and(fn () => $fresh->consumeForActivation($retry, 1))->toThrow(LogicException::class);

    $fresh->consumeForActivation($retry, 0);
    expect($fresh->isActivated())->toBeTrue()
        ->and($stale->isActivated())->toBeFalse()
        ->and(fn () => $fresh->consumeForActivation($retry, 0))->toThrow(LogicException::class);
});

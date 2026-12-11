<?php

declare(strict_types=1);

use Proxyma\Application\Execution\FiniteOutboundExecutor;
use Proxyma\Contracts\Execution\FiniteExecutionPort;
use Proxyma\Domain\Catalog\RouteKind;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\BlockedReason;
use Proxyma\Domain\Execution\ContentHash;
use Proxyma\Domain\Execution\DecodedTextBody;
use Proxyma\Domain\Execution\DeferralReason;
use Proxyma\Domain\Execution\Duration;
use Proxyma\Domain\Execution\ExecutionBlocked;
use Proxyma\Domain\Execution\ExecutionDeferred;
use Proxyma\Domain\Execution\ExecutionResult;
use Proxyma\Domain\Execution\ExecutionSucceeded;
use Proxyma\Domain\Execution\ExecutionUnknownAfterAuthorization;
use Proxyma\Domain\Execution\IdempotencyClass;
use Proxyma\Domain\Execution\OutboundRequest;
use Proxyma\Domain\Execution\OutcomeClassification;
use Proxyma\Domain\Execution\OutcomeDecision;
use Proxyma\Domain\Execution\PhysicalExecutionResult;
use Proxyma\Domain\Execution\PreparedHeaders;
use Proxyma\Domain\Execution\RequestTimeoutPolicy;
use Proxyma\Domain\Execution\ResponseDescriptor;
use Proxyma\Domain\Execution\RetryAt;
use Proxyma\Domain\Execution\RouteSelectionContext;
use Proxyma\Domain\Execution\SafeUrl;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Health\HealthAttribution;
use Proxyma\Domain\Outcomes\AttemptFacts;
use Proxyma\Domain\Outcomes\CallerOutcomeAction;
use Proxyma\Domain\Outcomes\OutcomePolicyTier;
use Proxyma\Domain\Outcomes\ResolvedOutcome;
use Proxyma\Domain\Outcomes\TechnicalClassification;
use Proxyma\Domain\Outcomes\TechnicalFailureKind;

/**
 * FiniteOutboundExecutor is the public (#[Api]) bounded retry/redirect loop for consumer-owned ports.
 * The port is scripted, so each case pins one bound or policy branch without a database or socket.
 */
final class ScriptedFinitePort implements FiniteExecutionPort
{
    /** @var list<array{url: string, target: string, attempt: int, hops: int, headers: list<string>, routes: RouteSelectionContext, id: string, timeouts: RequestTimeoutPolicy}> */
    public array $calls = [];

    /** @var list<int> */
    public array $budgetChecks = [];

    public int $budgetFailsAfter = PHP_INT_MAX;

    /** @var array<string, Uuid> */
    public array $redirects = [];

    /** @param list<Closure(OutboundRequest): (PhysicalExecutionResult|ExecutionResult)> $script */
    public function __construct(private array $script) {}

    public function executeAttempt(OutboundRequest $request, RouteSelectionContext $routes, int $attempt, int $redirects): PhysicalExecutionResult|ExecutionResult
    {
        $this->calls[] = ['url' => $request->url->reveal(), 'target' => $request->targetId->value, 'attempt' => $attempt,
            'hops' => $redirects, 'headers' => $request->headers->names(), 'routes' => $routes, 'id' => $request->operationId->value, 'timeouts' => $request->timeouts];
        $step = array_shift($this->script) ?? throw new LogicException('The executor sent more attempts than scripted.');

        return $step($request);
    }

    public function redirectTarget(Uuid $from, SafeUrl $destination): ?Uuid
    {
        return $this->redirects[$destination->reveal()] ?? null;
    }

    public function canStart(Duration $required): bool
    {
        $this->budgetChecks[] = $required->milliseconds;

        return count($this->budgetChecks) <= $this->budgetFailsAfter;
    }

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-01-01T00:00:00Z');
    }
}

function finiteTimeouts(int $attempts = 1, int $routes = 1, int $redirects = 0, array $delays = []): RequestTimeoutPolicy
{
    return new RequestTimeoutPolicy(1_000, 2_000, 5_000, 100, $attempts, $routes, $redirects, $delays);
}

function finiteRequest(?RequestTimeoutPolicy $timeouts = null, string $method = 'GET', IdempotencyClass $idempotency = IdempotencyClass::ReadOnly,
    ?int $sendLimit = null, string $url = 'https://api.example.test/v1/items', array $headers = ['accept' => 'application/json', 'authorization' => 'Bearer canary']): OutboundRequest
{
    return new OutboundRequest(Uuid::random(), Uuid::fromString('00000000-0000-4000-8000-000000000001'), $method, new SafeUrl($url),
        $timeouts ?? finiteTimeouts(), $idempotency, new PreparedHeaders($headers), sendLimit: $sendLimit);
}

/** @param array<string, list<string>> $headers */
function finiteStep(OutcomeDecision $decision, int $status = 200, array $headers = [], bool $redirect = false, ?Uuid $route = null,
    ?RequestTimeoutPolicy $timeouts = null, ?RetryAt $retryAfter = null, ?BlockedReason $blocked = null, bool $unknown = false, ?Uuid $attemptId = null): Closure
{
    return static function (OutboundRequest $request) use ($decision, $status, $headers, $redirect, $route, $timeouts, $retryAfter, $blocked, $unknown, $attemptId): PhysicalExecutionResult {
        $route ??= Uuid::fromString('00000000-0000-4000-8000-0000000000a1');
        $response = new ResponseDescriptor($status, $headers, new DecodedTextBody('body-'.$status), 10, 10);
        $facts = new AttemptFacts($request->operationId, $request->operationId, 1, 0, $request->method, $request->url, $request->url->origin,
            $request->targetId, 1, $route, RouteKind::Direct, null, 'direct', null, $request->idempotency, $status, null, 10, 10, 0, null,
            ContentHash::of('receipt'), null, $headers['location'][0] ?? null, true, true);
        $technical = new TechnicalClassification($facts, TechnicalFailureKind::HttpResponse, HealthAttribution::None, $decision,
            'fixture', isRedirect: $redirect);
        $outcome = new ResolvedOutcome($facts, $technical, new OutcomeClassification($decision, 'fixture', retryAfter: $retryAfter),
            CallerOutcomeAction::ReturnResponse, OutcomePolicyTier::Default, blockedReason: $blocked);
        $unknownResult = $unknown ? new ExecutionUnknownAfterAuthorization($request->operationId, $request->operationId, Uuid::random(), ContentHash::of('wire')) : null;

        return new PhysicalExecutionResult($attemptId ?? $request->operationId, $route, AttemptResult::delivered($response), $outcome,
            $timeouts ?? $request->timeouts, $unknownResult);
    };
}

it('returns the accepted response of the first attempt under the caller operation id', function (): void {
    $request = finiteRequest();
    $port = new ScriptedFinitePort([finiteStep(OutcomeDecision::Accept)]);

    $result = new FiniteOutboundExecutor(static fn (int $us): null => null)->execute($request, $port);

    expect($result)->toBeInstanceOf(ExecutionSucceeded::class)
        ->and($result->attemptIds)->toHaveCount(1)
        ->and($result->attemptIds[0]->equals($request->operationId))->toBeTrue()
        ->and($result->response->statusCode)->toBe(200)
        ->and($port->calls[0]['attempt'])->toBe(1)
        ->and($port->budgetChecks)->toBe([5_100]);
});

it('retries the same route with a fresh attempt id and sleeps the delay in bounded chunks', function (): void {
    $slept = [];
    $request = finiteRequest(finiteTimeouts(attempts: 3, delays: [2_500, 0]));
    $port = new ScriptedFinitePort([finiteStep(OutcomeDecision::RetrySameRoute, 503), finiteStep(OutcomeDecision::Accept)]);

    $result = new FiniteOutboundExecutor(static function (int $us) use (&$slept): void {
        $slept[] = $us;
    })->execute($request, $port);

    expect($result)->toBeInstanceOf(ExecutionSucceeded::class)
        ->and($result->attemptIds)->toHaveCount(2)
        ->and($result->attemptIds[1]->equals($request->operationId))->toBeFalse()
        ->and(array_column($port->calls, 'attempt'))->toBe([1, 2])
        ->and($port->calls[1]['routes']->preferUntried)->toBeFalse()
        ->and($slept)->toBe([1_000_000, 1_000_000, 500_000])
        ->and($port->budgetChecks)->toBe([5_100, 7_600, 6_600, 5_600, 5_100]);
});

it('asks for an untried route after a different-route decision and remembers the tried one', function (): void {
    $first = Uuid::fromString('00000000-0000-4000-8000-0000000000b1');
    $port = new ScriptedFinitePort([
        finiteStep(OutcomeDecision::RetryDifferentRoute, 502, route: $first),
        finiteStep(OutcomeDecision::Accept, route: Uuid::fromString('00000000-0000-4000-8000-0000000000b2')),
    ]);

    $result = new FiniteOutboundExecutor()->execute(finiteRequest(finiteTimeouts(attempts: 2, routes: 2)), $port);

    $routes = $port->calls[1]['routes'];
    expect($result)->toBeInstanceOf(ExecutionSucceeded::class)
        ->and($routes->preferUntried)->toBeTrue()
        ->and($routes->previousRouteId?->equals($first))->toBeTrue()
        ->and($routes->triedRouteIds)->toHaveCount(1);
});

it('never retries an ambiguous write and defers it as attempts exhausted with the last response', function (): void {
    $request = finiteRequest(finiteTimeouts(attempts: 3), 'POST', IdempotencyClass::AmbiguousWrite);
    $port = new ScriptedFinitePort([finiteStep(OutcomeDecision::RetrySameRoute, 503)]);

    $result = new FiniteOutboundExecutor()->execute($request, $port);

    expect($result)->toBeInstanceOf(ExecutionDeferred::class)
        ->and($result->reason)->toBe(DeferralReason::AttemptsExhausted)
        ->and($result->attemptIds)->toHaveCount(1)
        ->and($result->lastDeliveredResponse?->statusCode)->toBe(503)
        ->and($result->retryAt->value->format(DATE_ATOM))->toBe('2026-01-01T00:00:01+00:00')
        ->and($port->calls)->toHaveCount(1);
});

it('stops at maxAttempts even when every attempt asks for a retry', function (): void {
    $port = new ScriptedFinitePort([finiteStep(OutcomeDecision::RetrySameRoute, 500), finiteStep(OutcomeDecision::RetrySameRoute, 502)]);

    $result = new FiniteOutboundExecutor(static fn (int $us): null => null)->execute(finiteRequest(finiteTimeouts(attempts: 2)), $port);

    expect($result)->toBeInstanceOf(ExecutionDeferred::class)
        ->and($result->reason)->toBe(DeferralReason::AttemptsExhausted)
        ->and($result->attemptIds)->toHaveCount(2)
        ->and($result->lastDeliveredResponse?->statusCode)->toBe(502);
});

it('follows a same-origin redirect to the mapped target and keeps the caller headers', function (): void {
    $mapped = Uuid::fromString('00000000-0000-4000-8000-0000000000c1');
    $port = new ScriptedFinitePort([
        finiteStep(OutcomeDecision::Accept, 302, ['location' => ['/v1/moved']], redirect: true),
        finiteStep(OutcomeDecision::Accept),
    ]);
    $port->redirects['https://api.example.test/v1/moved'] = $mapped;

    $result = new FiniteOutboundExecutor()->execute(finiteRequest(finiteTimeouts(redirects: 1)), $port);

    expect($result)->toBeInstanceOf(ExecutionSucceeded::class)
        ->and($result->attemptIds)->toHaveCount(2)
        ->and($port->calls[1]['url'])->toBe('https://api.example.test/v1/moved')
        ->and($port->calls[1]['target'])->toBe($mapped->value)
        ->and($port->calls[1]['hops'])->toBe(1)
        ->and($port->calls[1]['attempt'])->toBe(1)
        ->and($port->calls[1]['headers'])->toBe(['accept', 'authorization']);
});

it('drops credentials and other caller headers when a redirect crosses origins', function (): void {
    $port = new ScriptedFinitePort([
        finiteStep(OutcomeDecision::Accept, 307, ['location' => ['https://cdn.example.test/blob']], redirect: true),
        finiteStep(OutcomeDecision::Accept),
    ]);
    $port->redirects['https://cdn.example.test/blob'] = Uuid::fromString('00000000-0000-4000-8000-0000000000c2');

    new FiniteOutboundExecutor()->execute(finiteRequest(finiteTimeouts(redirects: 2)), $port);

    expect($port->calls[1]['headers'])->toBe(['accept']);
});

it('blocks redirects that violate the URL policy', function (array $headers, int $maxRedirects, bool $mapped, string $url, string $method): void {
    $port = new ScriptedFinitePort([finiteStep(OutcomeDecision::Accept, 302, $headers, redirect: true)]);
    if ($mapped) {
        $port->redirects[new SafeUrl(str_starts_with($headers['location'][0] ?? '', 'http') ? $headers['location'][0] : 'https://api.example.test/v1/next')->reveal()]
            = Uuid::fromString('00000000-0000-4000-8000-0000000000c3');
    }
    $idempotency = $method === 'GET' ? IdempotencyClass::ReadOnly : IdempotencyClass::AmbiguousWrite;

    $result = new FiniteOutboundExecutor()->execute(finiteRequest(finiteTimeouts(redirects: $maxRedirects), $method, $idempotency, url: $url), $port);

    expect($result)->toBeInstanceOf(ExecutionBlocked::class)
        ->and($result->reason)->toBe(BlockedReason::UrlPolicyDenied)
        ->and($result->attemptIds)->toHaveCount(1)
        ->and($port->calls)->toHaveCount(1);
})->with([
    'missing location' => [[], 1, true, 'https://api.example.test/v1/items', 'GET'],
    'redirect budget spent' => [['location' => ['/v1/next']], 0, true, 'https://api.example.test/v1/items', 'GET'],
    'unsafe method' => [['location' => ['/v1/next']], 1, true, 'https://api.example.test/v1/items', 'DELETE'],
    'https downgrade' => [['location' => ['http://api.example.test/v1/next']], 1, true, 'https://api.example.test/v1/items', 'GET'],
    'loop back to a visited URL' => [['location' => ['https://api.example.test/v1/items']], 1, true, 'https://api.example.test/v1/items', 'GET'],
    'unmapped destination' => [['location' => ['/v1/next']], 1, false, 'https://api.example.test/v1/items', 'GET'],
    'unparseable location' => [['location' => ['https://exa mple.test/']], 1, false, 'https://api.example.test/v1/items', 'GET'],
]);

it('defers with the outcome retry hint and the dependency-unavailable default reason', function (?RetryAt $hint, string $expected): void {
    $port = new ScriptedFinitePort([finiteStep(OutcomeDecision::Defer, 429, retryAfter: $hint)]);

    $result = new FiniteOutboundExecutor()->execute(finiteRequest(), $port);

    expect($result)->toBeInstanceOf(ExecutionDeferred::class)
        ->and($result->reason)->toBe(DeferralReason::DependencyUnavailable)
        ->and($result->retryAt->value->format(DATE_ATOM))->toBe($expected)
        ->and($result->lastDeliveredResponse?->statusCode)->toBe(429);
})->with([
    'retry-after hint' => [new RetryAt(new DateTimeImmutable('2026-01-01T00:05:00Z')), '2026-01-01T00:05:00+00:00'],
]);

it('blocks with the outcome reason, defaulting to policy review', function (?BlockedReason $reason, BlockedReason $expected): void {
    $port = new ScriptedFinitePort([finiteStep(OutcomeDecision::Block, 403, blocked: $reason)]);

    $result = new FiniteOutboundExecutor()->execute(finiteRequest(), $port);

    expect($result)->toBeInstanceOf(ExecutionBlocked::class)->and($result->reason)->toBe($expected);
})->with([
    'explicit' => [BlockedReason::CredentialHold, BlockedReason::CredentialHold],
    'default' => [null, BlockedReason::PolicyReview],
]);

it('defers as slice exhausted when the budget cannot cover the next attempt or the retry delay', function (int $failsAfter, int $expectedCalls): void {
    $port = new ScriptedFinitePort([finiteStep(OutcomeDecision::RetrySameRoute, 503), finiteStep(OutcomeDecision::Accept)]);
    $port->budgetFailsAfter = $failsAfter;

    $result = new FiniteOutboundExecutor(static fn (int $us): null => null)->execute(finiteRequest(finiteTimeouts(attempts: 2, delays: [10])), $port);

    expect($result)->toBeInstanceOf(ExecutionDeferred::class)
        ->and($result->reason)->toBe(DeferralReason::SliceExhausted)
        ->and($port->calls)->toHaveCount($expectedCalls)
        ->and($result->attemptIds)->toHaveCount($expectedCalls);
})->with([
    'before the first send' => [0, 0],
    'during the retry delay' => [1, 1],
    'before the retry send' => [2, 1],
]);

it('enforces the caller send limit before the next physical send', function (): void {
    $port = new ScriptedFinitePort([finiteStep(OutcomeDecision::RetrySameRoute, 503)]);

    $result = new FiniteOutboundExecutor(static fn (int $us): null => null)->execute(finiteRequest(finiteTimeouts(attempts: 3), sendLimit: 1), $port);

    expect($result)->toBeInstanceOf(ExecutionBlocked::class)
        ->and($result->reason)->toBe(BlockedReason::PolicyReview)
        ->and($result->attemptIds)->toHaveCount(1);
});

it('merges earlier attempt ids into a terminal result the port returns directly', function (): void {
    $port = new ScriptedFinitePort([
        finiteStep(OutcomeDecision::RetrySameRoute, 503),
        static fn (OutboundRequest $request): ExecutionResult => new ExecutionBlocked(BlockedReason::OwnerLost, attemptIds: [$request->operationId]),
    ]);

    $result = new FiniteOutboundExecutor(static fn (int $us): null => null)->execute(finiteRequest(finiteTimeouts(attempts: 2)), $port);

    expect($result)->toBeInstanceOf(ExecutionBlocked::class)
        ->and($result->reason)->toBe(BlockedReason::OwnerLost)
        ->and($result->attemptIds)->toHaveCount(2);
});

it('keeps the previous delivered response when the port defers without one', function (): void {
    $port = new ScriptedFinitePort([
        finiteStep(OutcomeDecision::RetrySameRoute, 503),
        static fn (OutboundRequest $request): ExecutionResult => new ExecutionDeferred(DeferralReason::CapacityWait,
            new RetryAt(new DateTimeImmutable('2026-01-01T00:00:30Z')), [$request->operationId]),
    ]);

    $result = new FiniteOutboundExecutor(static fn (int $us): null => null)->execute(finiteRequest(finiteTimeouts(attempts: 2)), $port);

    expect($result)->toBeInstanceOf(ExecutionDeferred::class)
        ->and($result->reason)->toBe(DeferralReason::CapacityWait)
        ->and($result->attemptIds)->toHaveCount(2)
        ->and($result->lastDeliveredResponse?->statusCode)->toBe(503);
});

it('returns the unknown-after-authorization fact instead of retrying', function (): void {
    $port = new ScriptedFinitePort([finiteStep(OutcomeDecision::RetrySameRoute, 504, unknown: true)]);

    $result = new FiniteOutboundExecutor()->execute(finiteRequest(finiteTimeouts(attempts: 3)), $port);

    expect($result)->toBeInstanceOf(ExecutionUnknownAfterAuthorization::class)->and($port->calls)->toHaveCount(1);
});

it('rejects a port that reports another physical attempt id', function (): void {
    $port = new ScriptedFinitePort([finiteStep(OutcomeDecision::Accept, attemptId: Uuid::random())]);

    expect(fn (): ExecutionResult => new FiniteOutboundExecutor()->execute(finiteRequest(), $port))
        ->toThrow(LogicException::class, 'Physical operation correlation mismatch.');
});

it('rejects a port that narrows the bounds below what it already used', function (): void {
    $port = new ScriptedFinitePort([
        finiteStep(OutcomeDecision::Accept, 302, ['location' => ['/v1/next']], redirect: true),
        finiteStep(OutcomeDecision::Accept, timeouts: finiteTimeouts()),
    ]);
    $port->redirects['https://api.example.test/v1/next'] = Uuid::fromString('00000000-0000-4000-8000-0000000000c4');

    expect(fn (): ExecutionResult => new FiniteOutboundExecutor()->execute(finiteRequest(finiteTimeouts(redirects: 1)), $port))
        ->toThrow(LogicException::class, 'Physical port exceeded the prepared finite bounds.');
});

it('continues under the intersection of the caller bounds and the bounds the port resolved', function (): void {
    $caller = new RequestTimeoutPolicy(1_000, 2_000, 5_000, 100, 3, 3, 1, [0, 0]);
    $effective = new RequestTimeoutPolicy(800, 1_500, 3_000, 500, 2, 2, 0, [0]);
    $port = new ScriptedFinitePort([
        finiteStep(OutcomeDecision::RetrySameRoute, 503, timeouts: $effective),
        finiteStep(OutcomeDecision::RetrySameRoute, 503, timeouts: $effective),
    ]);

    $result = new FiniteOutboundExecutor(static fn (int $us): null => null)->execute(finiteRequest($caller), $port);

    $second = $port->calls[1]['timeouts'];
    expect($result)->toBeInstanceOf(ExecutionDeferred::class)
        ->and($result->reason)->toBe(DeferralReason::AttemptsExhausted)
        ->and($port->calls)->toHaveCount(2)
        ->and([$second->connectTimeoutMs, $second->readTimeoutMs, $second->totalTimeoutMs, $second->cleanupMarginMs])->toBe([800, 1_500, 3_000, 500])
        ->and([$second->maxAttempts, $second->maxDistinctRoutes, $second->maxRedirects])->toBe([2, 2, 0])
        ->and($port->budgetChecks)->toBe([5_100, 3_500]);
});

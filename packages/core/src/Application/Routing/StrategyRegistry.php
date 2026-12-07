<?php

declare(strict_types=1);

namespace Proxyma\Application\Routing;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Proxyma\Contracts\Routing\RandomIndex;
use Proxyma\Contracts\Routing\RouteSelectionStrategy;

#[Api(since: '1.0')]
final readonly class StrategyRegistry
{
    /** @var array<string, RouteSelectionStrategy> */
    private array $strategies;

    /** @param list<RouteSelectionStrategy>|null $strategies */
    public function __construct(RandomIndex $random, ?array $strategies = null)
    {
        $strategies ??= self::defaults($random);
        $indexed = [];
        foreach ($strategies as $strategy) {
            if (isset($indexed[$strategy->key()])) {
                throw new InvalidArgumentException('Duplicate strategy ID.');
            }
            $indexed[$strategy->key()] = $strategy;
        }
        $this->strategies = $indexed;
    }

    /** @param list<RouteSelectionStrategy> $strategies */
    public static function withExtensions(RandomIndex $random, array $strategies): self
    {
        return new self($random, [...self::defaults($random), ...$strategies]);
    }

    /** @return list<SelectionStrategy> */
    private static function defaults(RandomIndex $random): array
    {
        return array_map(static fn (string $id): SelectionStrategy => new SelectionStrategy($id, $random),
            ['uniform_random', 'least_recent_authorized', 'budget_aware_random']);
    }

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys($this->strategies);
    }

    public function get(string $id): RouteSelectionStrategy
    {
        return $this->strategies[$id] ?? throw new InvalidArgumentException('Unknown route strategy ID.');
    }
}

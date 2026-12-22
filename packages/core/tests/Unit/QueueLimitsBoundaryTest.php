<?php

declare(strict_types=1);

use Proxyma\Domain\Admission\QueueLimits;

it('enforces inclusive ticket TTL boundaries and preserves the default', function (): void {
    expect(QueueLimits::MAX_TICKET_TTL_MS)->toBe(60_000)
        ->and((new QueueLimits)->ticketTtlMs)->toBe(30_000)
        ->and((new QueueLimits(ticketTtlMs: 1))->ticketTtlMs)->toBe(1)
        ->and((new QueueLimits(ticketTtlMs: QueueLimits::MAX_TICKET_TTL_MS))->ticketTtlMs)->toBe(60_000)
        ->and(fn () => new QueueLimits(ticketTtlMs: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new QueueLimits(ticketTtlMs: QueueLimits::MAX_TICKET_TTL_MS + 1))->toThrow(InvalidArgumentException::class);
});

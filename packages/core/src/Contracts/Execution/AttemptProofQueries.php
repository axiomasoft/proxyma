<?php

declare(strict_types=1);

namespace Proxyma\Contracts\Execution;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;

#[Spi(kind: SpiKind::Call, since: '1.1')]
interface AttemptProofQueries
{
    /**
     * Verifies durable pre-dispatch refusal evidence without transaction-level checks or locks.
     */
    public function isDispatchRefusedNotSent(TenantKey $tenant, Uuid $operationId, Uuid $physicalAttemptId): bool;

    /**
     * Checks whether an authorized attempt record exists for the physical attempt.
     */
    public function hasAuthorizedAttempt(TenantKey $tenant, Uuid $physicalAttemptId): bool;

    /**
     * Checks whether a permit remains in reserved state without authorization or claim.
     */
    public function isPermitReservedUnclaimed(TenantKey $tenant, Uuid $permitId): bool;
}

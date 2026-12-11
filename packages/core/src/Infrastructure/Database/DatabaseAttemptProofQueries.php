<?php

declare(strict_types=1);

namespace Proxyma\Infrastructure\Database;

use Illuminate\Database\QueryException;
use Override;
use Packman\Attributes\Api;
use Proxyma\Contracts\Execution\AttemptProofQueries;
use Proxyma\Domain\Execution\PermitState;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\TenantKey;

#[Api(since: '1.1')]
final readonly class DatabaseAttemptProofQueries implements AttemptProofQueries
{
    public function __construct(private ConnectionScope $scope) {}

    #[Override]
    public function isDispatchRefusedNotSent(TenantKey $tenant, Uuid $operationId, Uuid $physicalAttemptId): bool
    {
        try {
            return PackageSchema::query($this->scope->connection, 'attempts')
                ->where('tenant_key', $tenant->value)
                ->where('operation_id', $operationId->value)
                ->where('physical_attempt_id', $physicalAttemptId->value)
                ->where('dispatch_outcome', 'not_dispatched')
                ->whereNotNull('dispatch_refused_at')
                ->exists();
        } catch (QueryException) {
            return false;
        }
    }

    #[Override]
    public function hasAuthorizedAttempt(TenantKey $tenant, Uuid $physicalAttemptId): bool
    {
        return PackageSchema::query($this->scope->connection, 'attempts')
            ->where('tenant_key', $tenant->value)
            ->where('physical_attempt_id', $physicalAttemptId->value)
            ->whereNotNull('authorized_at')
            ->exists();
    }

    #[Override]
    public function isPermitReservedUnclaimed(TenantKey $tenant, Uuid $permitId): bool
    {
        return PackageSchema::query($this->scope->connection, 'permits')
            ->where('tenant_key', $tenant->value)
            ->where('id', $permitId->value)
            ->where('state', PermitState::Reserved->value)
            ->whereNull('authorized_at')
            ->whereNull('claim_id')
            ->exists();
    }
}

<?php

declare(strict_types=1);

namespace Proxyma\Laravel\Console;

use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class HealthResetCommand extends OperationsCommand
{
    protected const ACTION = 'reset';

    #[Override]
    protected $signature = 'proxyma:health-reset {scope} {id} {--reason=} {--expected-revision=} {--idempotency-key=}';

    #[Override]
    protected $description = 'Audited revision-fenced reset to unknown in the trusted actor context';
}

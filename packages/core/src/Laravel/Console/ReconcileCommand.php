<?php

declare(strict_types=1);

namespace Proxyma\Laravel\Console;

use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ReconcileCommand extends OperationsCommand
{
    protected const ACTION = 'reconcile';

    #[Override]
    protected $signature = 'proxyma:reconcile {--limit=32 : Maximum operation roots, 1..64}';

    #[Override]
    protected $description = 'Reconcile one bounded page in the trusted tenant context without dispatching requests';
}

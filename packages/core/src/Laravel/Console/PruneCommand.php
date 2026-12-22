<?php

declare(strict_types=1);

namespace Proxyma\Laravel\Console;

use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class PruneCommand extends OperationsCommand
{
    protected const ACTION = 'prune';

    #[Override]
    protected $signature = 'proxyma:prune {--limit=} {--retention=2592000}';

    #[Override]
    protected $description = 'Prune one bounded page of safe preauthorization history';
}

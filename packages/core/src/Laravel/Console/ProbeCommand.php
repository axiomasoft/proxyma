<?php

declare(strict_types=1);

namespace Proxyma\Laravel\Console;

use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class ProbeCommand extends OperationsCommand
{
    protected const ACTION = 'probe';

    #[Override]
    protected $signature = 'proxyma:probe {profile} {route} {target} {--subject-type=operator} {--subject-id=probe} {--seconds=30}';

    #[Override]
    protected $description = 'Execute one HEAD probe using ordinary admission and pinned scopes';
}

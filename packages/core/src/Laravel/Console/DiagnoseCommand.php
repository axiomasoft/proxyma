<?php

declare(strict_types=1);

namespace Proxyma\Laravel\Console;

use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class DiagnoseCommand extends OperationsCommand
{
    protected const ACTION = 'diagnose';

    #[Override]
    protected $signature = 'proxyma:diagnose {profile} {target} {--subject-type=operator} {--subject-id=diagnostic} {--traffic=default}';

    #[Override]
    protected $description = 'Read-only advisory admission and policy explanation';
}

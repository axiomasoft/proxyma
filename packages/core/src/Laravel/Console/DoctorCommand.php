<?php

declare(strict_types=1);

namespace Proxyma\Laravel\Console;

use Override;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
final class DoctorCommand extends OperationsCommand
{
    protected const ACTION = 'doctor';

    #[Override]
    protected $signature = 'proxyma:doctor';

    #[Override]
    protected $description = 'Inspect schema, local transport capabilities and redacted configuration';
}

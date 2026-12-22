<?php

declare(strict_types=1);

namespace Proxyma\Domain\Execution;

use LogicException;
use Packman\Attributes\Api;

/** The clock exceeded latestStart. This alone is not proof of non-dispatch. */
#[Api(since: '1.4')]
final class DispatchWindowExpired extends LogicException {}

<?php

declare(strict_types=1);

namespace Proxyma\Filament\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Optional host-project resolver for Proxyma targets so policy and health pages can render
 * human-readable Select dropdowns instead of raw Target UUID text inputs.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface BindingTargetResolver
{
    /**
     * Map of [targetUuid => humanReadableLabel].
     *
     * @return array<string, string>
     */
    public function options(string $search = ''): array;

    /**
     * Human-readable label for a specific target UUID.
     */
    public function label(string $targetId): ?string;
}

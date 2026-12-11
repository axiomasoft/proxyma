<?php

declare(strict_types=1);

namespace Proxyma\Filament\Support;

use Override;
use Packman\Attributes\Internal;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Catalog\RouteProfile;
use Proxyma\Filament\Contracts\CatalogExtension;

/** @internal Default no-op implementation of CatalogExtension. */
#[Internal]
final class NullCatalogExtension implements CatalogExtension
{
    #[Override]
    public function extraTableColumns(string $kind): array
    {
        return [];
    }

    #[Override]
    public function extraFormComponents(string $kind): array
    {
        return [];
    }

    #[Override]
    public function extraRowData(string $kind, array $recordIds): array
    {
        return [];
    }

    #[Override]
    public function defaultFormData(string $kind): array
    {
        return [];
    }

    #[Override]
    public function hydrateFormData(string $kind, string $recordId): array
    {
        return [];
    }

    #[Override]
    public function afterSave(string $kind, Endpoint|Route|RouteProfile $entity, array $formData): void {}

    #[Override]
    public function afterRetire(string $kind, Endpoint $entity): void {}
}

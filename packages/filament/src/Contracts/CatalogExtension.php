<?php

declare(strict_types=1);

namespace Proxyma\Filament\Contracts;

use Filament\Schemas\Components\Component;
use Filament\Tables\Columns\Column;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Catalog\RouteProfile;

/**
 * Host-project extension point for Proxyma Filament catalog pages (endpoints, routes, profiles).
 * Enables custom table columns, extra form fields, batch row hydration, and post-save/retire sync hooks.
 */
#[Spi(kind: SpiKind::Implement, since: '1.1')]
interface CatalogExtension
{
    /**
     * Extra Filament table columns for the given catalog kind ('endpoint'|'route'|'profile').
     *
     * @return list<Column>
     */
    public function extraTableColumns(string $kind): array;

    /**
     * Extra Filament form components for the given catalog kind.
     *
     * @return list<Component>
     */
    public function extraFormComponents(string $kind): array;

    /**
     * Batch-loaded extra row data keyed by entity UUID for table rendering without N+1 queries.
     *
     * @param  list<string>  $recordIds
     * @return array<string, array<string, mixed>>
     */
    public function extraRowData(string $kind, array $recordIds): array;

    /**
     * Default values for extra form fields on a new record.
     *
     * @return array<string, mixed>
     */
    public function defaultFormData(string $kind): array;

    /**
     * Extra form field values when editing an existing record.
     *
     * @return array<string, mixed>
     */
    public function hydrateFormData(string $kind, string $recordId): array;

    /**
     * Hook invoked after a catalog entity is saved through Filament.
     *
     * @param  array<string, mixed>  $formData
     */
    public function afterSave(string $kind, Endpoint|Route|RouteProfile $entity, array $formData): void;

    /**
     * Hook invoked after an endpoint is retired through Filament.
     */
    public function afterRetire(string $kind, Endpoint $entity): void;
}

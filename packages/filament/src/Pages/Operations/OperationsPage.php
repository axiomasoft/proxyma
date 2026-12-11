<?php

declare(strict_types=1);

namespace Proxyma\Filament\Pages\Operations;

use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\Column;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Table;
use Illuminate\Pagination\Paginator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Override;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Application\Authorization\CatalogAccess;
use Proxyma\Application\Catalog\CatalogConflict;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Health\HealthScope;
use Proxyma\Filament\Internal\FilamentValue;
use Proxyma\Filament\ProxymaPlugin;
use Proxyma\Filament\Queries\OperationsQuery;
use Throwable;
use UnitEnum;

/** @property-read Schema $form */
#[Api(since: '1.0')]
abstract class OperationsPage extends Page implements HasTable
{
    use AuthorizesPage;
    use InteractsWithTable;

    protected static string $kind;

    #[Locked]
    public int $operationsPage = 1;

    /** @var array<string, mixed> */
    #[Locked]
    public array $editing = [];

    /** @var array<string, mixed> */
    public array $data = [];

    #[Override]
    public static function getSlug(?Panel $panel = null): string
    {
        $segment = static::$kind;
        $prefix = 'proxyma';
        try {
            $prefix = $panel !== null
                ? ProxymaPlugin::current($panel)->getSlugPrefix()
                : ProxymaPlugin::get()->getSlugPrefix();
        } catch (Throwable) {
            // Standalone Livewire test without registered panel plugin.
        }

        return $prefix !== '' ? "{$prefix}/{$segment}" : $segment;
    }

    #[Override]
    public static function getNavigationGroup(): string|UnitEnum|null
    {
        try {
            $group = ProxymaPlugin::get()->getOperationsNavigationGroup();
            if ($group !== null) {
                return $group;
            }
        } catch (Throwable) {
            // Standalone Livewire test without registered panel plugin.
        }

        return __('proxyma-filament::proxyma.navigation.operations_group');
    }

    #[Override]
    public static function getNavigationIcon(): string|BackedEnum|null
    {
        return match (static::$kind) {
            'budgets' => 'heroicon-o-scale',
            'health' => 'heroicon-o-heart',
            'attempts' => 'heroicon-o-paper-airplane',
            'audit' => 'heroicon-o-clipboard-document-list',
            default => 'heroicon-o-wrench-screwdriver',
        };
    }

    #[Override]
    public static function getNavigationSort(): ?int
    {
        return match (static::$kind) {
            'budgets' => 60,
            'health' => 70,
            'attempts' => 80,
            'audit' => 90,
            default => 100,
        };
    }

    #[Internal]
    public static function allowsDomainAccess(): bool
    {
        try {
            app(OperationsQuery::class)->authorize(static::$kind);

            return true;
        } catch (AuthorizationDenied) {
            return false;
        }
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    public function changePage(int $page): void
    {
        abort_unless(static::canAccess(), 403);
        $this->operationsPage = max(1, min(100000, $page));
    }

    public function edit(string $id): void
    {
        $this->command(function () use ($id): void {
            $row = app(OperationsQuery::class)->find(static::$kind, $id, $this->selectedHealthScope());
            abort_if($row === null, 404);
            $this->editing = $row + ['tenant' => app(TenantContextResolver::class)->resolve()->tenant->value, 'key' => Uuid::random()->value];
            $this->form->fill($this->editState($row) + ['reason' => '']);
        });
    }

    public function closeEditing(): void
    {
        $this->editing = [];
        $this->resetErrorBag();
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Textarea::make('reason')
                ->label(__('proxyma-filament::proxyma.common.reason'))
                ->placeholder(__('proxyma-filament::proxyma.common.reason_placeholder'))
                ->rows(2)
                ->required()
                ->maxLength(512),
        ])->statePath('data');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (?array $filters, int $page, int $recordsPerPage): Paginator => app(OperationsQuery::class)->page(
                static::$kind,
                page: $page,
                healthScope: $this->selectedHealthScope(),
                perPage: $recordsPerPage,
                scopeFilter: self::scopeFilterValue($filters),
            ))
            ->columns($this->tableColumns())
            ->filters($this->tableFilters())
            ->recordActions($this->tableRecordActions())
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading($this->emptyStateHeading())
            ->striped();
    }

    /** @param array<mixed>|null $filters */
    private static function scopeFilterValue(?array $filters): ?string
    {
        $scope = $filters['scope'] ?? null;
        $value = is_array($scope) ? ($scope['value'] ?? null) : null;

        return is_string($value) ? $value : null;
    }

    #[Unexposed]
    public function canCommand(string $ability): bool
    {
        if ($this->editing === []) {
            return false;
        }
        try {
            $this->assertEditing();
            app(CatalogAccess::class)->authorize(app(TenantContextResolver::class)->resolve()->tenant, $ability, new Uuid(FilamentValue::str($this->editing['id'] ?? null)));

            return true;
        } catch (AuthorizationDenied) {
            return false;
        }
    }

    /** @param array<string, mixed> $state */
    protected function actor(array $state): CatalogMutationActor
    {
        $this->assertEditing();

        return new CatalogMutationActor(
            app(TenantContextResolver::class)->resolve()->actor,
            FilamentValue::str($state['reason'] ?? null),
            FilamentValue::int($this->editing['revision'] ?? $this->editing['state_version'] ?? null),
            FilamentValue::str($this->editing['key'] ?? null),
        );
    }

    protected function assertEditing(): void
    {
        if ($this->editing === [] || FilamentValue::nullableStr($this->editing['tenant'] ?? null) !== app(TenantContextResolver::class)->resolve()->tenant->value) {
            throw new AuthorizationDenied;
        }
        app(OperationsQuery::class)->authorize(static::$kind);
        app(OperationsQuery::class)->authorize(static::$kind, FilamentValue::str($this->editing['id'] ?? null));
    }

    /** @param Closure(): void $command */
    protected function command(Closure $command): void
    {
        try {
            abort_unless(static::canAccess(), 403);
            $command();
        } catch (AuthorizationDenied) {
            abort(403);
        } catch (CatalogConflict|AdmissionRejected|InvalidArgumentException) {
            throw ValidationException::withMessages(['data' => __('proxyma-filament::proxyma.common.command_conflict')]);
        }
    }

    protected function selectedHealthScope(): HealthScope
    {
        return HealthScope::Route;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function editState(array $row): array
    {
        return [];
    }

    /** @return list<Column> */
    abstract protected function tableColumns(): array;

    /** @return list<BaseFilter> */
    protected function tableFilters(): array
    {
        return [];
    }

    /** @return list<Action> */
    protected function tableRecordActions(): array
    {
        return [];
    }

    protected function emptyStateHeading(): string
    {
        return __('proxyma-filament::proxyma.pages.'.static::$kind.'.empty');
    }
}

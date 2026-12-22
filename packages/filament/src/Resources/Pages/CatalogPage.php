<?php

declare(strict_types=1);

namespace Proxyma\Filament\Resources\Pages;

use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\Column;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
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
use Proxyma\Application\Catalog\CatalogConflict;
use Proxyma\Application\Catalog\CatalogInvalidMutation;
use Proxyma\Application\Catalog\CatalogNotFound;
use Proxyma\Application\Catalog\CatalogStorageFailure;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Contracts\Catalog\CatalogQueries;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Domain\Catalog\RouteProfile;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Filament\Actions\SaveCatalog;
use Proxyma\Filament\CatalogBrowser;
use Proxyma\Filament\Contracts\CatalogExtension;
use Proxyma\Filament\Internal\FilamentValue;
use Proxyma\Filament\ProxymaPlugin;
use Throwable;
use UnitEnum;

/** @property-read Schema $form */
#[Api(since: '1.0')]
abstract class CatalogPage extends Page implements HasTable
{
    use AuthorizesPage;
    use InteractsWithTable;

    #[Override]
    protected string $view = 'proxyma-filament::catalog';

    protected static string $kind;

    /** @var array<string, mixed> */
    public array $data = [];

    #[Locked]
    public string $recordId;

    #[Locked]
    public int $revision = 0;

    #[Locked]
    public int $catalogPage = 1;

    #[Override]
    public static function getSlug(?Panel $panel = null): string
    {
        $segment = match (static::$kind) {
            'endpoint' => 'endpoints',
            'route' => 'routes',
            'profile' => 'profiles',
            default => static::$kind,
        };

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
            $group = ProxymaPlugin::get()->getNavigationGroup();
            if ($group !== null) {
                return $group;
            }
        } catch (Throwable) {
            // Standalone Livewire test without registered panel plugin.
        }

        return __('proxyma-filament::proxyma.navigation.catalog_group');
    }

    #[Override]
    public static function getNavigationIcon(): string|BackedEnum|null
    {
        return match (static::$kind) {
            'endpoint' => 'heroicon-o-server-stack',
            'route' => 'heroicon-o-arrows-right-left',
            'profile' => 'heroicon-o-squares-2x2',
            default => 'heroicon-o-globe-alt',
        };
    }

    #[Override]
    public static function getNavigationSort(): ?int
    {
        return match (static::$kind) {
            'endpoint' => 10,
            'route' => 20,
            'profile' => 30,
            default => 50,
        };
    }

    #[Internal]
    public static function allowsDomainAccess(): bool
    {
        try {
            app(CatalogBrowser::class)->authorize(static::$kind);

            return true;
        } catch (AuthorizationDenied) {
            return false;
        }
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->newRecord();
    }

    public function newRecord(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->recordId = Uuid::random()->value;
        $this->revision = 0;
        $this->resetErrorBag();
        $extraDefaults = $this->catalogExtension()->defaultFormData(static::$kind);
        $this->form->fill($this->defaults() + $extraDefaults + ['reason' => '']);
    }

    public function changePage(int $page): void
    {
        abort_unless(static::canAccess(), 403);
        $this->catalogPage = max(1, min(100000, $page));
    }

    #[Unexposed]
    public function canSave(string $operation = 'upsert'): bool
    {
        try {
            app(SaveCatalog::class)->authorize(static::$kind, $this->recordId, $operation);

            return true;
        } catch (AuthorizationDenied) {
            return false;
        }
    }

    public function save(): void
    {
        $this->guardWrite();
        $state = $this->form->getState();
        try {
            $value = app(SaveCatalog::class)->save(static::$kind, $this->recordId, $this->revision, $state);
        } catch (CatalogConflict) {
            throw ValidationException::withMessages(['data' => __('proxyma-filament::proxyma.common.conflict')]);
        } catch (CatalogInvalidMutation|InvalidArgumentException) {
            throw ValidationException::withMessages(['data' => __('proxyma-filament::proxyma.common.invalid_input')]);
        } catch (CatalogStorageFailure) {
            throw ValidationException::withMessages(['data' => __('proxyma-filament::proxyma.common.storage_failure')]);
        } catch (CatalogNotFound) {
            abort(404);
        } catch (AuthorizationDenied) {
            abort(403);
        }

        $this->revision = $value->revision;
        $this->data['reason'] = '';
        $this->resetTable();

        try {
            $this->catalogExtension()->afterSave(static::$kind, $value, $state);
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);
            Notification::make()
                ->title(__('proxyma-filament::proxyma.common.saved_extension_failed'))
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('proxyma-filament::proxyma.common.saved'))
            ->success()
            ->send();
    }

    public function table(Table $table): Table
    {
        $columns = [
            ...$this->tableColumns(),
            ...$this->catalogExtension()->extraTableColumns(static::$kind),
        ];

        $actions = [
            Action::make('editRecord')
                ->label(__('proxyma-filament::proxyma.common.edit'))
                ->icon('heroicon-o-pencil-square')
                ->color('gray')
                ->action(function (array $record): void {
                    $this->edit(FilamentValue::str($record['id'] ?? null));
                }),
            ...$this->tableRecordActions(),
        ];

        return $table
            ->records(fn (?string $search, int $page, int $recordsPerPage): Paginator => app(CatalogBrowser::class)->page(
                static::$kind,
                page: $page,
                search: $search ?? '',
                perPage: $recordsPerPage,
            ))
            ->columns($columns)
            ->recordActions($actions)
            ->searchable()
            ->paginated([10, 25, 50])
            ->defaultPaginationPageOption(25)
            ->emptyStateHeading($this->emptyStateHeading())
            ->striped();
    }

    /** @return array<Action> */
    #[Override]
    protected function getHeaderActions(): array
    {
        return [
            Action::make('newRecordAction')
                ->label($this->createActionLabel())
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => $this->canSave())
                ->action(fn () => $this->newRecord()),
        ];
    }

    protected function guardWrite(string $operation = 'upsert'): void
    {
        abort_unless($this->canSave($operation), 403);
    }

    protected function load(string $id): Endpoint|Route|RouteProfile
    {
        try {
            $tenant = app(TenantContextResolver::class)->resolve()->tenant;
            $queries = app(CatalogQueries::class);
            $uuid = new Uuid($id);
            $value = match (static::$kind) {
                'endpoint' => $queries->findEndpoint($tenant, $uuid),
                'route' => $queries->findRoute($tenant, $uuid),
                'profile' => $queries->findProfile($tenant, $uuid),
                default => throw new InvalidArgumentException('Unknown catalog section.'),
            };
            abort_if($value === null || ! $value->tenantKey->equals($tenant), 404);
            $this->recordId = $id;
            $this->revision = $value->revision;
            $this->resetErrorBag();

            return $value;
        } catch (AuthorizationDenied) {
            abort(403);
        }
    }

    protected function reason(): Textarea
    {
        return Textarea::make('reason')
            ->label(__('proxyma-filament::proxyma.common.reason'))
            ->placeholder(__('proxyma-filament::proxyma.common.reason_placeholder'))
            ->rows(2)
            ->required()
            ->maxLength(512)
            ->columnSpanFull();
    }

    protected function catalogExtension(): CatalogExtension
    {
        return app(CatalogExtension::class);
    }

    /** @return list<Component> */
    protected function extraFormComponents(): array
    {
        return $this->catalogExtension()->extraFormComponents(static::$kind);
    }

    /** @return list<Action> */
    protected function tableRecordActions(): array
    {
        return [];
    }

    protected function formSectionHeading(): string
    {
        $pageKey = match (static::$kind) {
            'endpoint' => 'endpoints',
            'route' => 'routes',
            default => 'profiles',
        };

        return $this->revision > 0
            ? __('proxyma-filament::proxyma.pages.'.$pageKey.'.edit_heading').' · '.__('proxyma-filament::proxyma.common.revision').' '.$this->revision
            : __('proxyma-filament::proxyma.pages.'.$pageKey.'.create_heading');
    }

    protected function createActionLabel(): string
    {
        $pageKey = match (static::$kind) {
            'endpoint' => 'endpoints',
            'route' => 'routes',
            default => 'profiles',
        };

        return __('proxyma-filament::proxyma.pages.'.$pageKey.'.create_action');
    }

    protected function emptyStateHeading(): string
    {
        $pageKey = match (static::$kind) {
            'endpoint' => 'endpoints',
            'route' => 'routes',
            default => 'profiles',
        };

        return __('proxyma-filament::proxyma.pages.'.$pageKey.'.empty');
    }

    /** @return array<string, mixed> */
    #[Override]
    protected function getViewData(): array
    {
        return [
            'formHeading' => $this->formSectionHeading(),
        ];
    }

    /** @return list<Column> */
    abstract protected function tableColumns(): array;

    abstract public function edit(string $id): void;

    /** @return array<string, mixed> */
    abstract protected function defaults(): array;

    abstract public function form(Schema $schema): Schema;
}

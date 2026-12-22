<?php

declare(strict_types=1);

namespace Proxyma\Filament\Pages\Policy;

use BackedEnum;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Livewire\Attributes\Locked;
use Override;
use Packman\Attributes\Api;
use Packman\Attributes\Internal;
use Packman\Filament\Concerns\Authorization\AuthorizesPage;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Application\Authorization\CatalogAccess;
use Proxyma\Application\Extensions\DefinitionRegistry;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Policy\PolicyScope;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Filament\BindingEditor;
use Proxyma\Filament\Contracts\BindingTargetResolver;
use Proxyma\Filament\Internal\FilamentValue;
use Proxyma\Filament\ProxymaPlugin;
use Proxyma\Filament\Schemas\ProxymaSettingsSection;
use Throwable;
use UnitEnum;

/**
 * @property-read Schema $selector
 * @property-read Schema $form
 */
#[Api(since: '1.0')]
class BindingsPage extends Page
{
    use AuthorizesPage;

    #[Override]
    protected string $view = 'proxyma-filament::bindings';

    protected static bool $readOnly = false;

    /** @var array<string, mixed> */
    public array $selection = [];

    /** @var array<string, mixed> */
    public array $data = [];

    /** @var array<string, mixed> */
    #[Locked]
    public array $editing = [];

    #[Override]
    public static function getSlug(?Panel $panel = null): string
    {
        $segment = static::$readOnly ? 'policy-inspector' : 'bindings';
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
    public function getTitle(): string
    {
        return __('proxyma-filament::proxyma.pages.bindings.title');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('proxyma-filament::proxyma.pages.bindings.navigation');
    }

    #[Override]
    public function getSubheading(): ?string
    {
        return __('proxyma-filament::proxyma.pages.bindings.description');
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
        return 'heroicon-o-adjustments-horizontal';
    }

    #[Override]
    public static function getNavigationSort(): ?int
    {
        return 40;
    }

    #[Internal]
    public static function allowsDomainAccess(): bool
    {
        try {
            $tenant = app(TenantContextResolver::class)->resolve()->tenant;
            app(CatalogAccess::class)->authorize($tenant, 'policy.resolve', PolicyScope::Tenant->authorizationId($tenant, $tenant->value));

            return true;
        } catch (AuthorizationDenied) {
            return false;
        }
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);
        $this->selector->fill();
    }

    public function selector(Schema $schema): Schema
    {
        $definitions = app(DefinitionRegistry::class);
        $panelKeys = array_keys($definitions->panels());

        $targetField = app()->bound(BindingTargetResolver::class)
            ? Select::make('target')
                ->label('Цель (площадка / домен)')
                ->searchable()
                ->options(fn (): array => app(BindingTargetResolver::class)->options())
                ->getSearchResultsUsing(fn (string $search): array => app(BindingTargetResolver::class)->options($search))
                ->getOptionLabelUsing(fn (mixed $value): ?string => is_string($value) ? app(BindingTargetResolver::class)->label($value) : null)
                ->required()
                ->helperText('Выберите зарегистрированную цель из каталога проекта.')
            : TextInput::make('target')
                ->label('Идентификатор цели (UUID)')
                ->placeholder('00000000-0000-4000-8000-000000000000')
                ->required()
                ->uuid()
                ->helperText('UUID цели из каталога targets.');

        return $schema->components([
            Grid::make(['default' => 1, 'md' => 2])->schema([
                Select::make('panel')
                    ->label('Панель')
                    ->options(array_combine($panelKeys, $panelKeys))
                    ->required()
                    ->live()
                    ->helperText('Раздел приложения, для которого применяются настройки.'),
                Select::make('slot')
                    ->label('Слот')
                    ->options(function (Get $get) use ($definitions): array {
                        $panelKey = FilamentValue::nullableStr($get('panel'));
                        if ($panelKey === null || ! isset($definitions->panels()[$panelKey])) {
                            return [];
                        }
                        $slots = array_keys($definitions->panel($panelKey)->slots);

                        return array_combine($slots, $slots);
                    })
                    ->required()
                    ->helperText('Точка подключения политики внутри выбранной панели.'),
            ]),
            Grid::make(['default' => 1, 'md' => 3])->schema([
                TextInput::make('type')
                    ->label('Тип субъекта')
                    ->placeholder('например: source или provider')
                    ->required()
                    ->regex('/^[a-z][a-z0-9_.:-]{0,63}$/D'),
                TextInput::make('id')
                    ->label('ID субъекта')
                    ->placeholder('например: 42 или default')
                    ->required()
                    ->maxLength(255)
                    ->regex('/^[^\x00-\x20\x7f]+$/D'),
                $targetField,
            ]),
        ])->statePath('selection');
    }

    public function loadBinding(): void
    {
        abort_unless(static::canAccess(), 403);
        $selection = $this->selector->getState();
        try {
            $tenant = app(TenantContextResolver::class)->resolve()->tenant;
            $subject = new SubjectRef($tenant, FilamentValue::str($selection['type'] ?? null), FilamentValue::str($selection['id'] ?? null));
            $target = new Uuid(FilamentValue::str($selection['target'] ?? null));
            $state = app(BindingEditor::class)->open($subject, $target, FilamentValue::str($selection['panel'] ?? null), FilamentValue::str($selection['slot'] ?? null));
            $this->editing = $selection;
            $this->editing['tenant'] = $tenant->value;
            $this->resetErrorBag();
            $this->cacheSchema('form', null);
            $this->form->fill($state);
        } catch (AuthorizationDenied) {
            abort(403);
        }
    }

    public function form(Schema $schema): Schema
    {
        if ($this->editing === []) {
            return $schema->components([])->statePath('data');
        }
        $selection = $this->editing;
        $subject = fn (): SubjectRef => new SubjectRef(
            new TenantKey(FilamentValue::str($selection['tenant'] ?? null)),
            FilamentValue::str($selection['type'] ?? null),
            FilamentValue::str($selection['id'] ?? null),
        );

        return $schema->components([
            ProxymaSettingsSection::make(
                $subject,
                FilamentValue::str($selection['panel'] ?? null),
                FilamentValue::str($selection['slot'] ?? null),
                new Uuid(FilamentValue::str($selection['target'] ?? null)),
                '',
                static::$readOnly,
            ),
        ])->statePath('data');
    }

    public function save(): void
    {
        abort_if(static::$readOnly || $this->editing === [], 403);
        try {
            app(BindingEditor::class)->save($this->form->getState());
            $this->loadBinding();
            Notification::make()
                ->title(__('proxyma-filament::proxyma.common.saved'))
                ->success()
                ->send();
        } catch (AuthorizationDenied) {
            abort(403);
        }
    }

    #[Unexposed]
    public function isReadOnly(): bool
    {
        return static::$readOnly;
    }
}

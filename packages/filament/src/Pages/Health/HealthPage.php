<?php

declare(strict_types=1);

namespace Proxyma\Filament\Pages\Health;

use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Tables\Columns\TextColumn;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Override;
use Packman\Attributes\Api;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Application\Authorization\CatalogAccess;
use Proxyma\Application\Health\ResetHealth;
use Proxyma\Application\Health\ReviewedProbe;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Domain\Catalog\CatalogMutationActor;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Domain\Health\HealthScope;
use Proxyma\Domain\Policy\SubjectChain;
use Proxyma\Domain\Policy\SubjectRef;
use Proxyma\Filament\CatalogBrowser;
use Proxyma\Filament\Contracts\BindingTargetResolver;
use Proxyma\Filament\Internal\FilamentValue;
use Proxyma\Filament\Pages\Operations\OperationsPage;

/**
 * @property-read Schema $probeSelector
 * @property-read Schema $probeForm
 */
#[Api(since: '1.0')]
class HealthPage extends OperationsPage
{
    #[Override]
    protected string $view = 'proxyma-filament::filament.pages.health-page';

    #[Override]
    protected static string $kind = 'health';

    #[Locked]
    public string $healthScope = 'route_health';

    /** @var array<string, mixed> */
    #[Locked]
    public array $probeReview = [];

    /** @var array<string, mixed> */
    #[Locked]
    public array $probeResult = [];

    /** @var array<string, mixed> */
    public array $probeSelection = [];

    /** @var array<string, mixed> */
    public array $probeData = [];

    #[Override]
    public function getTitle(): string
    {
        return __('proxyma-filament::proxyma.pages.health.title');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('proxyma-filament::proxyma.pages.health.navigation');
    }

    #[Override]
    public function getSubheading(): ?string
    {
        return __('proxyma-filament::proxyma.pages.health.description');
    }

    public function mount(): void
    {
        parent::mount();
        $this->probeSelector->fill();
    }

    public function chooseScope(string $scope): void
    {
        $this->command(function () use ($scope): void {
            $this->healthScope = (HealthScope::tryFrom($scope) ?? throw new InvalidArgumentException('Unknown health scope.'))->value;
            $this->operationsPage = 1;
            $this->editing = [];
            $this->resetTable();
        });
    }

    public function resetHealth(): void
    {
        $this->command(function (): void {
            $this->assertEditing();
            abort_unless($this->canCommand('health.reset'), 403);
            $id = FilamentValue::str($this->editing['id'] ?? null);
            app(ResetHealth::class)->handle(HealthScope::from(FilamentValue::str($this->editing['scope'] ?? null)), new Uuid($id),
                app(TenantContextResolver::class)->resolve()->tenant, $this->actor($this->form->getState()));
            $this->edit($id);
            $this->resetTable();
            Notification::make()
                ->title(__('proxyma-filament::proxyma.common.saved'))
                ->success()
                ->send();
        });
    }

    protected function tableColumns(): array
    {
        return [
            TextColumn::make('state')
                ->label('Состояние')
                ->badge()
                ->formatStateUsing(static fn (?string $state): string => self::stateLabel((string) $state))
                ->color(static fn (?string $state): string => match ($state) {
                    'closed' => 'success',
                    'open' => 'danger',
                    'half_open' => 'warning',
                    default => 'gray',
                }),
            TextColumn::make('reason_code')
                ->label('Причина блокировки')
                ->placeholder('нет')
                ->fontFamily('mono')
                ->badge()
                ->color(static fn (?string $state): string => $state !== null ? 'warning' : 'gray'),
            TextColumn::make('open_until')
                ->label('Блокировка до (UTC)')
                ->placeholder('без срока / нет')
                ->fontFamily('mono')
                ->size('xs'),
            TextColumn::make('probe_until')
                ->label('Проверка до (UTC)')
                ->placeholder('нет')
                ->fontFamily('mono')
                ->size('xs')
                ->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('health_epoch')
                ->label('Эпоха / ревизия')
                ->formatStateUsing(static fn (mixed $state, array $record): string => 'e'.FilamentValue::str($state ?? 0).' · r'.FilamentValue::str($record['state_version'] ?? 0))
                ->color('gray'),
            TextColumn::make('id')
                ->label('ID области')
                ->fontFamily('mono')
                ->size('xs')
                ->copyable(),
        ];
    }

    #[Override]
    protected function tableRecordActions(): array
    {
        return [
            Action::make('openScope')
                ->label(__('proxyma-filament::proxyma.common.open'))
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->action(fn (array $record) => $this->edit(FilamentValue::str($record['id'] ?? null))),
        ];
    }

    public function probeSelector(Schema $schema): Schema
    {
        $targetField = app()->bound(BindingTargetResolver::class)
            ? Select::make('target')
                ->label('Цель (площадка / домен)')
                ->searchable()
                ->options(fn (): array => app(BindingTargetResolver::class)->options())
                ->getSearchResultsUsing(fn (string $search): array => app(BindingTargetResolver::class)->options($search))
                ->getOptionLabelUsing(fn (mixed $value): ?string => is_string($value) ? app(BindingTargetResolver::class)->label($value) : null)
                ->required()
            : TextInput::make('target')->label('ID цели (UUID)')->required()->uuid();

        return $schema->components([
            Grid::make(['default' => 1, 'md' => 3])->schema([
                Select::make('profile')
                    ->label('Профиль маршрутов')
                    ->searchable()
                    ->options(fn (): array => app(CatalogBrowser::class)->options('profile'))
                    ->getSearchResultsUsing(fn (string $search): array => app(CatalogBrowser::class)->options('profile', $search))
                    ->required(),
                Select::make('route')
                    ->label('Маршрут')
                    ->searchable()
                    ->options(fn (): array => app(CatalogBrowser::class)->options('route'))
                    ->getSearchResultsUsing(fn (string $search): array => app(CatalogBrowser::class)->options('route', $search))
                    ->required(),
                $targetField,
            ]),
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('subject_type')->label('Тип субъекта')->default('operator')->required()->regex('/^[a-z][a-z0-9_.:-]{0,63}$/D'),
                TextInput::make('subject_id')->label('ID субъекта')->default('probe')->required()->maxLength(255),
            ]),
        ])->statePath('probeSelection');
    }

    public function probeForm(Schema $schema): Schema
    {
        return $schema->components([
            Textarea::make('reason')
                ->label('Причина проверки')
                ->rows(2)
                ->required()
                ->maxLength(512),
        ])->statePath('probeData');
    }

    public function previewProbe(): void
    {
        $this->command(function (): void {
            $selection = $this->probeSelector->getState();
            $tenant = app(TenantContextResolver::class)->resolve()->tenant;
            $review = app(ReviewedProbe::class)->review(
                new SubjectChain(new SubjectRef($tenant, FilamentValue::str($selection['subject_type'] ?? null), FilamentValue::str($selection['subject_id'] ?? null))),
                new Uuid(FilamentValue::str($selection['profile'] ?? null)),
                new Uuid(FilamentValue::str($selection['route'] ?? null)),
                new Uuid(FilamentValue::str($selection['target'] ?? null)),
            );
            $this->probeReview = $review + $selection + ['tenant' => $tenant->value, 'key' => Uuid::random()->value];
            $this->probeResult = [];
            $this->probeForm->fill(['reason' => '']);
        });
    }

    #[Unexposed]
    public function canProbe(): bool
    {
        if ($this->probeReview === [] || FilamentValue::nullableStr($this->probeReview['tenant'] ?? null) !== app(TenantContextResolver::class)->resolve()->tenant->value) {
            return false;
        }
        try {
            app(CatalogAccess::class)->authorize(app(TenantContextResolver::class)->resolve()->tenant, 'health.probe.execute', new Uuid(FilamentValue::str($this->probeReview['route'] ?? null)));

            return true;
        } catch (AuthorizationDenied) {
            return false;
        }
    }

    public function probe(): void
    {
        $this->command(function (): void {
            abort_unless($this->canProbe(), 403);
            $review = $this->probeReview;
            $context = app(TenantContextResolver::class)->resolve();
            $state = $this->probeForm->getState();
            $versionsRaw = FilamentValue::assoc($review['versions'] ?? []);
            $versions = [];
            foreach ($versionsRaw as $k => $v) {
                $versions[$k] = is_int($v) ? $v : FilamentValue::str($v);
            }
            $epochsRaw = FilamentValue::assoc($review['epochs'] ?? []);
            $epochs = [];
            foreach ($epochsRaw as $k => $v) {
                $epochs[$k] = FilamentValue::int($v);
            }
            $this->probeResult = app(ReviewedProbe::class)->execute(
                new SubjectChain(new SubjectRef($context->tenant, FilamentValue::str($review['subject_type'] ?? null), FilamentValue::str($review['subject_id'] ?? null))),
                new Uuid(FilamentValue::str($review['profile'] ?? null)),
                new Uuid(FilamentValue::str($review['route'] ?? null)),
                new Uuid(FilamentValue::str($review['target'] ?? null)),
                $versions,
                $epochs,
                new CatalogMutationActor($context->actor, FilamentValue::str($state['reason'] ?? null), FilamentValue::int($versions['policy'] ?? null), FilamentValue::str($review['key'] ?? null)),
            );
            $this->resetTable();
        });
    }

    protected function selectedHealthScope(): HealthScope
    {
        return HealthScope::from($this->healthScope);
    }

    private static function stateLabel(string $state): string
    {
        $key = 'proxyma-filament::proxyma.health_states.'.$state;
        $translated = __($key);

        return $translated !== $key ? $translated : $state;
    }
}

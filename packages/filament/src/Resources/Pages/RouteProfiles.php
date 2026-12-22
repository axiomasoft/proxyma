<?php

declare(strict_types=1);

namespace Proxyma\Filament\Resources\Pages;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use LogicException;
use Override;
use Packman\Attributes\Api;
use Proxyma\Application\Routing\StrategyRegistry;
use Proxyma\Domain\Catalog\RouteProfile;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Filament\CatalogBrowser;
use Proxyma\Filament\Internal\FilamentValue;

#[Api(since: '1.0')]
class RouteProfiles extends CatalogPage
{
    #[Override]
    protected static string $kind = 'profile';

    /** Stable host-facing gate key (`pages.proxyma-profiles`); the URL slug is built separately by getSlug(). */
    protected static ?string $packmanKey = 'proxyma-profiles';

    #[Override]
    public function getTitle(): string
    {
        return __('proxyma-filament::proxyma.pages.profiles.title');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('proxyma-filament::proxyma.pages.profiles.navigation');
    }

    #[Override]
    public function getSubheading(): ?string
    {
        return __('proxyma-filament::proxyma.pages.profiles.description');
    }

    /** @return array<string, mixed> */
    protected function defaults(): array
    {
        return ['profile_key' => '', 'member_route_ids' => [], 'strategy_key' => 'uniform_random'];
    }

    protected function tableColumns(): array
    {
        return [
            TextColumn::make('profile_key')
                ->label('Ключ профиля')
                ->searchable()
                ->fontFamily('mono')
                ->weight('medium'),
            TextColumn::make('member_count')
                ->label('Маршрутов в профиле')
                ->badge()
                ->formatStateUsing(static fn (mixed $state): string => FilamentValue::int($state ?? 0) === 0
                    ? '0 · отправка запрещена'
                    : FilamentValue::str($state ?? 0))
                ->color(static fn (mixed $state): string => FilamentValue::int($state ?? 0) === 0 ? 'danger' : 'success'),
            TextColumn::make('strategy_key')
                ->label('Стратегия выбора')
                ->badge()
                ->color('gray')
                ->formatStateUsing(static fn (?string $state): string => self::strategyLabel($state ?? '')),
            TextColumn::make('revision')
                ->label('Ревизия')
                ->formatStateUsing(static fn (mixed $state): string => 'r'.FilamentValue::str($state ?? 0))
                ->color('gray')
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('profile_key')
                    ->label('Ключ профиля')
                    ->placeholder('например: parsing-residential')
                    ->required()
                    ->regex('/^[a-z0-9][a-z0-9_.:-]{0,127}$/D')
                    ->helperText('Идентификатор профиля, на который ссылаются политики и рабочие станции.'),
                Select::make('strategy_key')
                    ->label('Стратегия выбора маршрута')
                    ->options(fn (): array => self::strategyOptions())
                    ->required()
                    ->helperText('Как распределять запросы между маршрутами внутри этого профиля.'),
            ]),
            Select::make('member_route_ids')
                ->label('Состав маршрутов')
                ->multiple()
                ->searchable()
                ->default([])
                ->options(fn (): array => app(CatalogBrowser::class)->options('route'))
                ->getSearchResultsUsing(fn (string $search): array => app(CatalogBrowser::class)->options('route', $search))
                ->getOptionLabelsUsing(function (array $values): array {
                    $labels = [];
                    foreach ($values as $id) {
                        if (! is_string($id)) {
                            continue;
                        }
                        $label = app(CatalogBrowser::class)->optionLabel('route', $id);
                        if ($label !== null) {
                            $labels[$id] = $label;
                        }
                    }

                    return $labels;
                })
                ->helperText('Пустой профиль запрещает отправку. Прямой маршрут допускается только при явном включении в профиль и разрешении effective policy.')
                ->columnSpanFull(),
            ...$this->extraFormComponents(),
            $this->reason(),
        ])->statePath('data');
    }

    public function edit(string $id): void
    {
        $value = $this->load($id);
        if (! $value instanceof RouteProfile) {
            throw new LogicException('Expected RouteProfile catalog entity.');
        }
        $extra = $this->catalogExtension()->hydrateFormData('profile', $id);
        $this->form->fill([
            'profile_key' => $value->profileKey,
            'member_route_ids' => array_map(static fn (Uuid $routeId): string => $routeId->value, $value->memberRouteIds),
            'strategy_key' => $value->strategyKey,
            'reason' => '',
        ] + $extra);
    }

    /** @return array<string, string> */
    private static function strategyOptions(): array
    {
        $keys = app()->bound(StrategyRegistry::class)
            ? app(StrategyRegistry::class)->keys()
            : ['uniform_random', 'least_recent_authorized', 'budget_aware_random'];

        $options = [];
        foreach ($keys as $key) {
            $options[$key] = self::strategyLabel($key);
        }

        return $options;
    }

    private static function strategyLabel(string $key): string
    {
        return match ($key) {
            'uniform_random' => 'Случайный равномерный (uniform_random)',
            'least_recent_authorized' => 'Наименее недавно использованный (least_recent_authorized)',
            'budget_aware_random' => 'Случайный с учётом лимитов (budget_aware_random)',
            default => $key,
        };
    }
}

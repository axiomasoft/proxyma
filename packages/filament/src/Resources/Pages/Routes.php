<?php

declare(strict_types=1);

namespace Proxyma\Filament\Resources\Pages;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use LogicException;
use Override;
use Packman\Attributes\Api;
use Proxyma\Domain\Catalog\Route;
use Proxyma\Filament\CatalogBrowser;
use Proxyma\Filament\Internal\FilamentValue;

#[Api(since: '1.0')]
class Routes extends CatalogPage
{
    #[Override]
    protected static string $kind = 'route';

    /** Stable host-facing gate key (`pages.proxyma-routes`); the URL slug is built separately by getSlug(). */
    protected static ?string $packmanKey = 'proxyma-routes';

    #[Override]
    public function getTitle(): string
    {
        return __('proxyma-filament::proxyma.pages.routes.title');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('proxyma-filament::proxyma.pages.routes.navigation');
    }

    #[Override]
    public function getSubheading(): ?string
    {
        return __('proxyma-filament::proxyma.pages.routes.description');
    }

    /** @return array<string, mixed> */
    protected function defaults(): array
    {
        return ['route_key' => '', 'kind' => 'proxy', 'endpoint_id' => null, 'enabled' => true,
            'egress_key' => '', 'conservative_pool' => true, 'independence_group' => null];
    }

    protected function tableColumns(): array
    {
        return [
            TextColumn::make('route_key')
                ->label('Ключ маршрута')
                ->searchable()
                ->fontFamily('mono')
                ->weight('medium'),
            TextColumn::make('kind')
                ->label('Тип')
                ->badge()
                ->formatStateUsing(static fn (?string $state): string => $state === 'direct' ? 'Прямой' : 'Прокси')
                ->color(static fn (?string $state): string => $state === 'direct' ? 'warning' : 'info'),
            TextColumn::make('endpoint_label')
                ->label('Узел прокси')
                ->placeholder('— (прямой выход)')
                ->fontFamily('mono'),
            IconColumn::make('enabled')
                ->label('Включён')
                ->boolean(),
            TextColumn::make('egress_key')
                ->label('Выходной пул (egress)')
                ->fontFamily('mono')
                ->color('gray'),
            TextColumn::make('revision')
                ->label('Ревизия')
                ->formatStateUsing(static fn (mixed $state): string => 'r'.FilamentValue::str($state))
                ->color('gray')
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('route_key')
                    ->label('Ключ маршрута')
                    ->placeholder('например: ru-res-01')
                    ->required()
                    ->regex('/^[a-z0-9][a-z0-9_.:-]{0,127}$/D')
                    ->helperText('Уникальный системный идентификатор маршрута (латиница в нижнем регистре, цифры, ., :, -, _).'),
                Select::make('kind')
                    ->label('Тип маршрута')
                    ->options(['proxy' => 'Через прокси-узел', 'direct' => 'Прямой выход (без прокси)'])
                    ->required()
                    ->live()
                    ->helperText('Прямой маршрут работает только при явном разрешении в политике.'),
            ]),
            Grid::make(['default' => 1, 'md' => 2])->schema([
                Select::make('endpoint_id')
                    ->label('Узел прокси')
                    ->searchable()
                    ->options(fn (): array => app(CatalogBrowser::class)->options('endpoint'))
                    ->getSearchResultsUsing(fn (string $search): array => app(CatalogBrowser::class)->options('endpoint', $search))
                    ->getOptionLabelUsing(fn (mixed $value): ?string => is_string($value) ? app(CatalogBrowser::class)->optionLabel('endpoint', $value) : null)
                    ->required(fn (Get $get): bool => $get('kind') === 'proxy')
                    ->prohibited(fn (Get $get): bool => $get('kind') === 'direct')
                    ->helperText('Физический прокси-сервер, через который пойдёт трафик. Для прямого выхода поле должно быть пустым.'),
                TextInput::make('egress_key')
                    ->label('Выходной пул (egress / NAT)')
                    ->placeholder('например: pool:provider-a')
                    ->required()
                    ->regex('/^[a-z0-9][a-z0-9_.:-]{0,127}$/D')
                    ->different('route_key')
                    ->helperText('Идентификатор внешнего IP/NAT-пула, чтобы лимиты корректно учитывали общий выход.'),
            ]),
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('independence_group')
                    ->label('Группа независимости (опционально)')
                    ->nullable()
                    ->regex('/^[a-z0-9][a-z0-9_.:-]{0,127}$/D')
                    ->different('egress_key')
                    ->helperText('Позволяет различать независимых провайдеров при оценке массовых сбоев.'),
                Grid::make(1)->schema([
                    Toggle::make('enabled')
                        ->label('Маршрут включён')
                        ->required(),
                    Toggle::make('conservative_pool')
                        ->label('Объединять неизвестные выходы в общий пул')
                        ->helperText('Рекомендуется для резидентских/ротируемых пулов с неизвестным внешним IP.')
                        ->required(),
                ]),
            ]),
            ...$this->extraFormComponents(),
            $this->reason(),
        ])->statePath('data');
    }

    public function edit(string $id): void
    {
        $value = $this->load($id);
        if (! $value instanceof Route) {
            throw new LogicException('Expected Route catalog entity.');
        }
        $extra = $this->catalogExtension()->hydrateFormData('route', $id);
        $this->form->fill([
            'route_key' => $value->routeKey,
            'kind' => $value->kind->value,
            'endpoint_id' => $value->endpointId?->value,
            'enabled' => $value->enabled,
            'egress_key' => $value->egress->key,
            'conservative_pool' => $value->egress->conservativePoolFallback,
            'independence_group' => $value->independenceGroup,
            'reason' => '',
        ] + $extra);
    }
}

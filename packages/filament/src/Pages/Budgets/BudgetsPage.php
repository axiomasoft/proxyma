<?php

declare(strict_types=1);

namespace Proxyma\Filament\Pages\Budgets;

use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Override;
use Packman\Attributes\Api;
use Proxyma\Application\Admission\QuotaService;
use Proxyma\Contracts\Authorization\TenantContextResolver;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Filament\Internal\FilamentValue;
use Proxyma\Filament\Pages\Operations\OperationsPage;

#[Api(since: '1.0')]
class BudgetsPage extends OperationsPage
{
    protected string $view = 'proxyma-filament::filament.pages.budgets-page';

    protected static string $kind = 'budgets';

    #[Override]
    public function getTitle(): string
    {
        return __('proxyma-filament::proxyma.pages.budgets.title');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('proxyma-filament::proxyma.pages.budgets.navigation');
    }

    #[Override]
    public function getSubheading(): ?string
    {
        return __('proxyma-filament::proxyma.pages.budgets.description');
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('hour_limit')
                    ->label('Квота за календарный час UTC')
                    ->integer()
                    ->minValue(0)
                    ->maxValue(PHP_INT_MAX)
                    ->helperText('Пусто — нет дополнительной квоты; 0 — полный запрет.'),
                TextInput::make('day_limit')
                    ->label('Квота за календарные сутки UTC')
                    ->integer()
                    ->minValue(0)
                    ->maxValue(PHP_INT_MAX)
                    ->helperText('Пусто — нет дополнительной квоты; 0 — полный запрет.'),
            ]),
            Textarea::make('reason')
                ->label(__('proxyma-filament::proxyma.common.reason'))
                ->placeholder(__('proxyma-filament::proxyma.common.reason_placeholder'))
                ->rows(2)
                ->required()
                ->maxLength(512),
        ])->statePath('data');
    }

    protected function tableColumns(): array
    {
        return [
            TextColumn::make('scope')
                ->label('Уровень')
                ->badge()
                ->formatStateUsing(static fn (?string $state): string => self::scopeLabel((string) $state))
                ->color(static fn (?string $state): string => match ($state) {
                    'origin', 'route-origin', 'egress-origin' => 'info',
                    'route' => 'primary',
                    'probe' => 'warning',
                    'traffic' => 'gray',
                    default => 'gray',
                }),
            TextColumn::make('emission_interval_us')
                ->label('Лимит скорости (GCRA)')
                ->formatStateUsing(static fn (mixed $state, array $record): string => self::formatGcraRate(
                    FilamentValue::int($state ?? 0),
                    FilamentValue::int($record['burst'] ?? 1),
                ))
                ->description(static fn (array $record): string => 'GCRA rate: '.FilamentValue::str($record['emission_interval_us'] ?? 0).' µs · burst '.FilamentValue::str($record['burst'] ?? 0)),
            TextColumn::make('inflight')
                ->label('Активные (inflight)')
                ->badge()
                ->formatStateUsing(static fn (mixed $state, array $record): string => FilamentValue::str($state ?? 0).' / '.FilamentValue::str($record['max_inflight'] ?? '—'))
                ->color(static fn (mixed $state, array $record): string => FilamentValue::int($state ?? 0) >= FilamentValue::int($record['max_inflight'] ?? PHP_INT_MAX) ? 'danger' : 'success'),
            TextColumn::make('quotas')
                ->label('Календарные квоты UTC')
                ->formatStateUsing(static function (mixed $state, array $record): string {
                    $quotas = [];
                    if (is_array($record['quotas'] ?? null)) {
                        foreach ($record['quotas'] as $entry) {
                            if (is_array($entry)) {
                                $quotas[] = FilamentValue::assoc($entry);
                            }
                        }
                    }

                    return self::formatQuotas($quotas);
                })
                ->placeholder('Не настроена (остальные ограничения действуют)')
                ->wrap(),
            TextColumn::make('next_eligible_at')
                ->label('Доступен с (UTC)')
                ->placeholder('ограничен / не определено')
                ->fontFamily('mono')
                ->size('xs'),
            TextColumn::make('cooldown_until')
                ->label('Пауза (cooldown)')
                ->placeholder('нет')
                ->badge()
                ->color(static fn (?string $state): string => $state !== null ? 'warning' : 'gray'),
            TextColumn::make('id')
                ->label('ID бюджета')
                ->fontFamily('mono')
                ->size('xs')
                ->copyable()
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    #[Override]
    protected function tableFilters(): array
    {
        $scopes = ['origin', 'route', 'route-origin', 'egress-origin', 'tenant', 'panel', 'entity', 'operation', 'traffic', 'probe', 'system'];
        $options = [];
        foreach ($scopes as $scope) {
            $options[$scope] = self::scopeLabel($scope);
        }

        return [
            SelectFilter::make('scope')
                ->label('Уровень бюджета')
                ->options($options),
        ];
    }

    #[Override]
    protected function tableRecordActions(): array
    {
        return [
            Action::make('openBudget')
                ->label('Настроить квоту')
                ->icon('heroicon-o-adjustments-horizontal')
                ->color('gray')
                ->action(fn (array $record) => $this->edit(FilamentValue::str($record['id'] ?? null))),
        ];
    }

    public function updateBudget(): void
    {
        $this->command(function (): void {
            $this->assertEditing();
            abort_unless($this->canCommand('catalog.budget.configure') && FilamentValue::bool($this->editing['editable'] ?? false), 403);
            $state = $this->form->getState();
            $id = FilamentValue::str($this->editing['id'] ?? null);
            app(QuotaService::class)->configure(app(TenantContextResolver::class)->resolve()->tenant, new Uuid($id),
                FilamentValue::nullableInt($state['hour_limit'] ?? null),
                FilamentValue::nullableInt($state['day_limit'] ?? null),
                FilamentValue::int($this->editing['revision'] ?? null), $this->actor($state));
            $this->edit($id);
            $this->resetTable();
            Notification::make()
                ->title(__('proxyma-filament::proxyma.common.saved'))
                ->success()
                ->send();
        });
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function editState(array $row): array
    {
        return ['hour_limit' => $row['hour_limit'] ?? null, 'day_limit' => $row['day_limit'] ?? null];
    }

    private static function scopeLabel(string $scope): string
    {
        $key = 'proxyma-filament::proxyma.budget_scopes.'.$scope;
        $translated = __($key);

        return $translated !== $key ? $translated : $scope;
    }

    private static function formatGcraRate(int $intervalUs, int $burst): string
    {
        if ($intervalUs <= 0) {
            return 'Без задержки · burst '.$burst;
        }
        if ($intervalUs >= 60_000_000) {
            $minutes = round($intervalUs / 60_000_000, 1);

            return "1 запр. / {$minutes} мин · burst {$burst}";
        }
        if ($intervalUs >= 1_000_000) {
            $seconds = round($intervalUs / 1_000_000, 2);

            return "1 запр. / {$seconds} с · burst {$burst}";
        }
        $rps = round(1_000_000 / $intervalUs, 1);

        return "{$rps} запр./с · burst {$burst}";
    }

    /** @param list<array<string, mixed>> $quotas */
    private static function formatQuotas(array $quotas): string
    {
        if ($quotas === []) {
            return 'Не настроена (остальные ограничения действуют)';
        }
        $parts = [];
        foreach ($quotas as $quota) {
            $window = FilamentValue::str($quota['window'] ?? '');
            $consumed = FilamentValue::str($quota['consumed'] ?? '—');
            $reserved = FilamentValue::str($quota['reserved'] ?? '—');
            $limit = FilamentValue::str($quota['limit'] ?? '—');
            $parts[] = "Fixed UTC calendar {$window}: consumed {$consumed} · reserved {$reserved} · limit {$limit}";
        }

        return implode(' | ', $parts);
    }
}

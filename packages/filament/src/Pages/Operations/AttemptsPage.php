<?php

declare(strict_types=1);

namespace Proxyma\Filament\Pages\Operations;

use Filament\Actions\Action;
use Filament\Tables\Columns\TextColumn;
use Override;
use Packman\Attributes\Api;
use Proxyma\Filament\Internal\FilamentValue;

#[Api(since: '1.0')]
class AttemptsPage extends OperationsPage
{
    #[Override]
    protected string $view = 'proxyma-filament::filament.pages.attempts-page';

    #[Override]
    protected static string $kind = 'attempts';

    #[Override]
    public function getTitle(): string
    {
        return __('proxyma-filament::proxyma.pages.attempts.title');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('proxyma-filament::proxyma.pages.attempts.navigation');
    }

    #[Override]
    public function getSubheading(): ?string
    {
        return __('proxyma-filament::proxyma.pages.attempts.description');
    }

    protected function tableColumns(): array
    {
        return [
            TextColumn::make('status')
                ->label('Статус')
                ->badge()
                ->formatStateUsing(static fn (?string $state): string => self::statusLabel((string) $state))
                ->color(static fn (?string $state): string => match ($state) {
                    'delivered' => 'success',
                    'failed' => 'danger',
                    'unknown_after_authorization' => 'warning',
                    'authorized' => 'info',
                    default => 'gray',
                }),
            TextColumn::make('authorized_at')
                ->label('Авторизована')
                ->fontFamily('mono')
                ->size('xs'),
            TextColumn::make('completed_at')
                ->label('Завершена')
                ->placeholder('нет receipt')
                ->fontFamily('mono')
                ->size('xs'),
            TextColumn::make('id')
                ->label('ID попытки')
                ->fontFamily('mono')
                ->size('xs')
                ->copyable()
                ->limit(18),
            TextColumn::make('operation_id')
                ->label('Операция')
                ->fontFamily('mono')
                ->size('xs')
                ->copyable()
                ->limit(18),
        ];
    }

    #[Override]
    protected function tableRecordActions(): array
    {
        return [
            Action::make('diagnose')
                ->label('Диагностика')
                ->icon('heroicon-o-magnifying-glass')
                ->color('gray')
                ->action(fn (array $record) => $this->edit(FilamentValue::str($record['id'] ?? null))),
        ];
    }

    private static function statusLabel(string $status): string
    {
        $key = 'proxyma-filament::proxyma.attempt_statuses.'.$status;
        $translated = __($key);

        return $translated !== $key ? $translated : $status;
    }
}

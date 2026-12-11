<?php

declare(strict_types=1);

namespace Proxyma\Filament\Pages\Operations;

use Filament\Tables\Columns\TextColumn;
use Override;
use Packman\Attributes\Api;
use Proxyma\Filament\Internal\FilamentValue;

#[Api(since: '1.0')]
class AuditPage extends OperationsPage
{
    protected string $view = 'proxyma-filament::filament.pages.audit-page';

    protected static string $kind = 'audit';

    #[Override]
    public function getTitle(): string
    {
        return __('proxyma-filament::proxyma.pages.audit.title');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('proxyma-filament::proxyma.pages.audit.navigation');
    }

    #[Override]
    public function getSubheading(): ?string
    {
        return __('proxyma-filament::proxyma.pages.audit.description');
    }

    protected function tableColumns(): array
    {
        return [
            TextColumn::make('created_at')
                ->label('Время')
                ->fontFamily('mono')
                ->size('xs'),
            TextColumn::make('ability')
                ->label('Операция')
                ->badge()
                ->color('info')
                ->fontFamily('mono'),
            TextColumn::make('entity_type')
                ->label('Сущность')
                ->formatStateUsing(static fn (?string $state, array $record): string => ($state ?? '').':'.substr(FilamentValue::str($record['entity_id'] ?? ''), 0, 8))
                ->tooltip(static fn (array $record): string => FilamentValue::str($record['entity_type'] ?? '').':'.FilamentValue::str($record['entity_id'] ?? ''))
                ->fontFamily('mono')
                ->size('xs'),
            TextColumn::make('revision')
                ->label('Ревизия')
                ->formatStateUsing(static fn (mixed $state, array $record): string => 'r'.FilamentValue::str($record['previous_revision'] ?? 0).' → r'.FilamentValue::str($state ?? 0))
                ->color('gray'),
            TextColumn::make('actor_type')
                ->label('Тип исполнителя')
                ->badge()
                ->color('gray'),
            TextColumn::make('actor_id')
                ->label('Исполнитель (SHA-256)')
                ->fontFamily('mono')
                ->size('xs')
                ->copyable()
                ->tooltip(static fn (?string $state): ?string => $state)
                ->limit(16),
            TextColumn::make('reason')
                ->label('Причина (SHA-256)')
                ->fontFamily('mono')
                ->size('xs')
                ->copyable()
                ->tooltip(static fn (?string $state): ?string => $state)
                ->limit(16),
        ];
    }
}

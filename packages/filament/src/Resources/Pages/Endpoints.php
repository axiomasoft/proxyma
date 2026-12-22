<?php

declare(strict_types=1);

namespace Proxyma\Filament\Resources\Pages;

use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use LogicException;
use Override;
use Packman\Attributes\Api;
use Proxyma\Application\Authorization\AuthorizationDenied;
use Proxyma\Application\Catalog\CatalogConflict;
use Proxyma\Application\Catalog\CatalogInvalidMutation;
use Proxyma\Application\Catalog\CatalogNotFound;
use Proxyma\Application\Catalog\CatalogStorageFailure;
use Proxyma\Domain\Catalog\CanonicalOrigin;
use Proxyma\Domain\Catalog\Endpoint;
use Proxyma\Domain\Catalog\ProxyProtocol;
use Proxyma\Filament\Actions\SaveCatalog;
use Proxyma\Filament\Internal\FilamentValue;
use Throwable;

/** @property-read Schema $credentials */
#[Api(since: '1.0')]
class Endpoints extends CatalogPage
{
    #[Override]
    protected static string $kind = 'endpoint';

    /** Stable host-facing gate key (`pages.proxyma-endpoints`); the URL slug is built separately by getSlug(). */
    protected static ?string $packmanKey = 'proxyma-endpoints';

    /** @var array<string, mixed> */
    public array $credentialData = [];

    #[Override]
    public function getTitle(): string
    {
        return __('proxyma-filament::proxyma.pages.endpoints.title');
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return __('proxyma-filament::proxyma.pages.endpoints.navigation');
    }

    #[Override]
    public function getSubheading(): ?string
    {
        return __('proxyma-filament::proxyma.pages.endpoints.description');
    }

    /** @return array<string, mixed> */
    protected function defaults(): array
    {
        $this->credentialData = [];

        return ['protocol' => 'http', 'host' => '', 'port' => 8080, 'credential_status' => 'Не заданы'];
    }

    protected function tableColumns(): array
    {
        return [
            TextColumn::make('label')
                ->label('Адрес прокси')
                ->searchable()
                ->copyable()
                ->fontFamily('mono')
                ->weight('medium'),
            TextColumn::make('protocol')
                ->label('Протокол')
                ->badge()
                ->formatStateUsing(static fn (?string $state): string => strtoupper((string) $state))
                ->color(static fn (?string $state): string => match ($state) {
                    'https', 'socks5h' => 'success',
                    'socks5' => 'info',
                    default => 'gray',
                }),
            TextColumn::make('has_credentials')
                ->label('Авторизация')
                ->badge()
                ->formatStateUsing(static fn (mixed $state, array $record): string => FilamentValue::bool($state ?? false)
                    ? 'Задана · v'.FilamentValue::str($record['credential_version'] ?? 1)
                    : 'Без пароля')
                ->color(static fn (mixed $state): string => FilamentValue::bool($state ?? false) ? 'success' : 'gray'),
            TextColumn::make('revision')
                ->label('Ревизия')
                ->formatStateUsing(static fn (mixed $state): string => 'r'.FilamentValue::str($state ?? 0))
                ->color('gray')
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    #[Override]
    protected function tableRecordActions(): array
    {
        return [
            Action::make('retireEndpoint')
                ->label(__('proxyma-filament::proxyma.pages.endpoints.retire_action'))
                ->icon('heroicon-o-archive-box-x-mark')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading(__('proxyma-filament::proxyma.pages.endpoints.retire_heading'))
                ->modalDescription(__('proxyma-filament::proxyma.pages.endpoints.retire_description'))
                ->schema([
                    Textarea::make('reason')
                        ->label(__('proxyma-filament::proxyma.common.reason'))
                        ->required()
                        ->maxLength(512),
                ])
                ->visible(function (array $record): bool {
                    try {
                        app(SaveCatalog::class)->authorize('endpoint', FilamentValue::str($record['id'] ?? null), 'retire');

                        return true;
                    } catch (AuthorizationDenied) {
                        return false;
                    }
                })
                ->action(function (array $record, array $data): void {
                    try {
                        $id = FilamentValue::str($record['id'] ?? null);
                        $retired = app(SaveCatalog::class)->retireEndpoint(
                            $id,
                            FilamentValue::int($record['revision'] ?? null),
                            FilamentValue::str($data['reason'] ?? null),
                        );
                    } catch (CatalogConflict) {
                        Notification::make()
                            ->title(__('proxyma-filament::proxyma.common.conflict'))
                            ->danger()
                            ->send();

                        return;
                    } catch (CatalogInvalidMutation|InvalidArgumentException) {
                        Notification::make()
                            ->title(__('proxyma-filament::proxyma.common.invalid_input'))
                            ->danger()
                            ->send();

                        return;
                    } catch (CatalogStorageFailure) {
                        Notification::make()
                            ->title(__('proxyma-filament::proxyma.common.storage_failure'))
                            ->danger()
                            ->send();

                        return;
                    } catch (CatalogNotFound) {
                        abort(404);
                    } catch (AuthorizationDenied) {
                        abort(403);
                    }

                    if ($this->recordId === $id) {
                        $this->newRecord();
                    }
                    $this->resetTable();

                    try {
                        $this->catalogExtension()->afterRetire('endpoint', $retired);
                    } catch (ValidationException $exception) {
                        throw $exception;
                    } catch (Throwable $exception) {
                        report($exception);
                        Notification::make()
                            ->title(__('proxyma-filament::proxyma.common.retired_extension_failed'))
                            ->warning()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('proxyma-filament::proxyma.common.retired'))
                        ->success()
                        ->send();
                }),
        ];
    }

    public function form(Schema $schema): Schema
    {
        $protocolOptions = [];
        foreach (ProxyProtocol::cases() as $case) {
            if ($case === ProxyProtocol::Socks5h) {
                continue;
            }
            $protocolOptions[$case->value] = strtoupper($case->value);
        }

        return $schema->components([
            Grid::make(['default' => 1, 'md' => 3])->schema([
                Select::make('protocol')
                    ->label('Протокол')
                    ->options($protocolOptions)
                    ->in(array_keys($protocolOptions))
                    ->required()
                    ->helperText('Схема подключения к прокси-серверу.'),
                TextInput::make('host')
                    ->label('Хост или IP')
                    ->placeholder('proxy.example.com или 192.0.2.10')
                    ->required()
                    ->maxLength(253)
                    ->rule(static fn (): Closure => static function (string $attribute, mixed $value, Closure $fail): void {
                        if (! is_string($value) || preg_match('/[\x00-\x20\x7f\/@]/', $value) === 1 || str_contains($value, '://')) {
                            $fail('Укажите корректное доменное имя или IP-адрес без схемы, пути и учётных данных.');

                            return;
                        }
                        try {
                            CanonicalOrigin::normalizeHost($value);
                        } catch (InvalidArgumentException) {
                            $fail('Укажите корректное доменное имя или IP-адрес без схемы, пути и учётных данных.');
                        }
                    })
                    ->helperText('Доменное имя или IP-адрес сервера.'),
                TextInput::make('port')
                    ->label('Порт')
                    ->integer()
                    ->minValue(1)
                    ->maxValue(65535)
                    ->required()
                    ->helperText('Порт подключения (1–65535).'),
            ]),
            TextInput::make('credential_status')
                ->label('Статус авторизации')
                ->disabled()
                ->dehydrated(false)
                ->helperText('Пароль задаётся и обновляется отдельно в блоке авторизации после создания узла.'),
            ...$this->extraFormComponents(),
            $this->reason(),
        ])->statePath('data');
    }

    public function credentials(Schema $schema): Schema
    {
        return $schema->components([
            Grid::make(['default' => 1, 'md' => 2])->schema([
                TextInput::make('username')
                    ->label('Логин (имя пользователя)')
                    ->autocomplete('off')
                    ->helperText('Оставьте пустым, если прокси не требует логин.'),
                TextInput::make('password')
                    ->label('Новый пароль / секрет')
                    ->password()
                    ->revealable()
                    ->autocomplete('new-password')
                    ->placeholder('••••••••')
                    ->required(),
            ]),
            Textarea::make('reason')
                ->label('Причина смены пароля')
                ->rows(2)
                ->required()
                ->maxLength(512),
        ])->statePath('credentialData');
    }

    public function edit(string $id): void
    {
        $this->credentialData = [];
        $value = $this->load($id);
        if (! $value instanceof Endpoint) {
            throw new LogicException('Expected Endpoint catalog entity.');
        }
        $extra = $this->catalogExtension()->hydrateFormData('endpoint', $id);
        $this->form->fill([
            'protocol' => $value->protocol->value,
            'host' => $value->host,
            'port' => $value->port,
            'credential_status' => $value->credential === null ? 'Не заданы' : '•••••••• · v'.$value->credential->version,
            'reason' => '',
        ] + $extra);
    }

    public function rotateCredentials(): void
    {
        try {
            $this->guardWrite('rotate-credentials');
            abort_if($this->revision === 0, 404);
            $state = $this->credentials->getState();
            $value = app(SaveCatalog::class)->rotate($this->recordId, $this->revision, FilamentValue::str($state['reason'] ?? null), $state);
            $this->revision = $value->revision;
            $this->data['credential_status'] = $value->credential === null ? 'Не заданы' : '•••••••• · v'.$value->credential->version;
            $this->resetTable();
            Notification::make()
                ->title(__('proxyma-filament::proxyma.common.rotated'))
                ->success()
                ->send();
        } catch (CatalogConflict) {
            throw ValidationException::withMessages(['credentialData' => __('proxyma-filament::proxyma.common.conflict')]);
        } catch (CatalogInvalidMutation|InvalidArgumentException) {
            throw ValidationException::withMessages(['credentialData' => __('proxyma-filament::proxyma.common.invalid_input')]);
        } catch (CatalogStorageFailure) {
            throw ValidationException::withMessages(['credentialData' => __('proxyma-filament::proxyma.common.storage_failure')]);
        } catch (CatalogNotFound) {
            abort(404);
        } catch (AuthorizationDenied) {
            abort(403);
        } finally {
            $this->credentialData = [];
        }
    }
}

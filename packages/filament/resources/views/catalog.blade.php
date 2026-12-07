<x-filament-panels::page>
    <div class="space-y-6">
        {{ $this->table }}

        <x-filament::section
            :heading="$formHeading"
            :description="$revision > 0 ? __('proxyma-filament::proxyma.common.revision').': '.$revision.'. При конфликте обновите запись из таблицы.' : null"
        >
            <form wire:submit="save" class="space-y-4">
                {{ $this->form }}

                @error ('data')
                    <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                @enderror

                @if ($this->canSave())
                    <div class="flex items-center gap-3 pt-2">
                        <x-filament::button type="submit">
                            {{ __('proxyma-filament::proxyma.common.save') }}
                        </x-filament::button>
                        @if ($revision > 0)
                            <x-filament::button type="button" color="gray" wire:click="newRecord">
                                {{ __('proxyma-filament::proxyma.common.cancel') }}
                            </x-filament::button>
                        @endif
                    </div>
                @endif
            </form>
        </x-filament::section>

        @if ($this instanceof \Proxyma\Filament\Resources\Pages\Endpoints && $revision > 0)
            <x-filament::section
                :heading="__('proxyma-filament::proxyma.pages.endpoints.credentials_heading')"
                :description="__('proxyma-filament::proxyma.pages.endpoints.credentials_hint')"
                collapsible
            >
                <form wire:submit="rotateCredentials" class="space-y-4">
                    {{ $this->credentials }}

                    @error ('credentialData')
                        <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                    @enderror

                    @if ($this->canSave('rotate-credentials'))
                        <div class="pt-2">
                            <x-filament::button type="submit" color="warning">
                                {{ __('proxyma-filament::proxyma.pages.endpoints.rotate_button') }}
                            </x-filament::button>
                        </div>
                    @endif
                </form>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>

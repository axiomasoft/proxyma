<x-filament-panels::page>
    <div class="space-y-6">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Inflight — учётная граница активных lease (не число физических сокетов после сбоя). Показаны собственные бюджеты тенанта; общие ограничения дополнительно проверяются ядром.
        </p>

        {{ $this->table }}

        @if ($editing !== [])
            <x-filament::section
                :heading="__('proxyma-filament::proxyma.pages.budgets.edit_heading')"
                :description="'Бюджет '.$editing['id'].' · r'.$editing['revision']"
            >
                <form wire:submit="updateBudget" class="space-y-4">
                    {{ $this->form }}

                    @error ('data')
                        <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                    @enderror

                    <div class="flex items-center gap-3 pt-2">
                        @if ($editing['editable'] && $this->canCommand('catalog.budget.configure'))
                            <x-filament::button type="submit">
                                {{ __('proxyma-filament::proxyma.pages.budgets.update_button') }}
                            </x-filament::button>
                        @endif
                        <x-filament::button type="button" color="gray" wire:click="closeEditing">
                            {{ __('proxyma-filament::proxyma.common.cancel') }}
                        </x-filament::button>
                    </div>
                </form>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>

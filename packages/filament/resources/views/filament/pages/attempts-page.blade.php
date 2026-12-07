<x-filament-panels::page>
    <div class="space-y-6">
        <p class="text-sm text-gray-500 dark:text-gray-400">
            Только диагностика; повторная отправка вслепую (blind retry) недоступна.
        </p>

        {{ $this->table }}

        @if ($editing !== [])
            <x-filament::section
                :heading="__('proxyma-filament::proxyma.pages.attempts.details_heading')"
                :description="__('proxyma-filament::proxyma.pages.attempts.privacy_note')"
            >
                <dl class="grid grid-cols-1 gap-4 sm:grid-cols-3 text-sm">
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">ID попытки</dt>
                        <dd class="font-mono text-xs mt-1">{{ $editing['id'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Операция</dt>
                        <dd class="font-mono text-xs mt-1">{{ $editing['operation_id'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Физическая попытка</dt>
                        <dd class="font-mono text-xs mt-1">{{ $editing['physical_attempt_id'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Статус</dt>
                        <dd class="font-mono text-xs mt-1">{{ $editing['status'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Авторизована</dt>
                        <dd class="font-mono text-xs mt-1">{{ $editing['authorized_at'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Завершена</dt>
                        <dd class="font-mono text-xs mt-1">{{ $editing['completed_at'] ?? 'нет receipt' }}</dd>
                    </div>
                </dl>

                <div class="pt-4">
                    <x-filament::button type="button" color="gray" wire:click="closeEditing">
                        {{ __('proxyma-filament::proxyma.common.cancel') }}
                    </x-filament::button>
                </div>
            </x-filament::section>
        @endif
    </div>
</x-filament-panels::page>

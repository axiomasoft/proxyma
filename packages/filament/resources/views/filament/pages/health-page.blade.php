<x-filament-panels::page>
    <div class="space-y-6">
        <x-filament::tabs>
            @foreach (['profile_health', 'route_health', 'route_target_health', 'target_health'] as $scope)
                <x-filament::tabs.item
                    :active="$healthScope === $scope"
                    wire:click="chooseScope('{{ $scope }}')"
                >
                    {{ __('proxyma-filament::proxyma.health_scopes.'.$scope) }}
                </x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>

        {{ $this->table }}

        @if ($editing !== [])
            <x-filament::section
                :heading="__('proxyma-filament::proxyma.pages.health.reset_heading')"
                :description="$editing['scope'].':'.$editing['id'].' · эпоха '.$editing['health_epoch'].' · ревизия '.$editing['state_version']"
            >
                <form wire:submit="resetHealth" class="space-y-4">
                    {{ $this->form }}

                    <div class="flex items-center gap-3 pt-2">
                        @if ($this->canCommand('health.reset'))
                            <x-filament::button type="submit" color="warning">
                                {{ __('proxyma-filament::proxyma.pages.health.reset_button') }}
                            </x-filament::button>
                        @endif
                        <x-filament::button type="button" color="gray" wire:click="closeEditing">
                            {{ __('proxyma-filament::proxyma.common.cancel') }}
                        </x-filament::button>
                    </div>
                </form>
            </x-filament::section>
        @endif

        <x-filament::section
            :heading="__('proxyma-filament::proxyma.pages.health.probe_heading')"
            :description="__('proxyma-filament::proxyma.pages.health.probe_description')"
            collapsible
            :collapsed="$probeReview === [] && $probeResult === []"
        >
            <div class="space-y-4">
                <form wire:submit="previewProbe" class="space-y-4">
                    {{ $this->probeSelector }}

                    <div class="pt-2">
                        <x-filament::button type="submit" color="gray">
                            {{ __('proxyma-filament::proxyma.pages.health.probe_preview_button') }}
                        </x-filament::button>
                    </div>
                </form>

                @if ($probeReview !== [])
                    <div class="rounded-lg border border-gray-200 dark:border-white/10 p-4 space-y-2 text-sm">
                        <p class="font-medium">Подготовленная проверка (один HEAD-запрос без повторов):</p>
                        <p class="font-mono text-xs text-gray-500">
                            Profile {{ $probeReview['profile'] }} · route {{ $probeReview['route'] }} · target {{ $probeReview['target'] }}
                        </p>
                        <ul class="list-disc list-inside text-xs font-mono text-gray-600 dark:text-gray-300 space-y-1">
                            @foreach ($probeReview['versions'] as $scope => $revision)
                                <li>{{ $scope }} · revision {{ $revision }} · epoch {{ $probeReview['epochs'][$scope] ?? '—' }}</li>
                            @endforeach
                        </ul>
                    </div>

                    <form wire:submit="probe" class="space-y-4">
                        {{ $this->probeForm }}

                        @if ($this->canProbe())
                            <x-filament::button type="submit" color="primary">
                                {{ __('proxyma-filament::proxyma.pages.health.probe_execute_button') }}
                            </x-filament::button>
                        @endif
                    </form>
                @endif

                @if ($probeResult !== [])
                    <div class="rounded-lg border border-success-500/30 bg-success-50 dark:bg-success-950/30 p-4 text-sm">
                        Проверка принята: operation <span class="font-mono">{{ $probeResult['operation_id'] }}</span>.
                        Проверьте раздел «Попытки отправки»; неизвестный исход требует диагностики, не повторной отправки.
                    </div>
                @endif
            </div>
        </x-filament::section>

        @error ('data')
            <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
        @enderror
    </div>
</x-filament-panels::page>

<x-filament-panels::page>
    <div class="space-y-6">
        <x-filament::section
            :heading="__('proxyma-filament::proxyma.pages.bindings.selector_heading')"
            :description="__('proxyma-filament::proxyma.pages.bindings.selector_description')"
        >
            <form wire:submit="loadBinding" class="space-y-4">
                {{ $this->selector }}

                <div class="pt-2">
                    <x-filament::button type="submit">
                        {{ __('proxyma-filament::proxyma.pages.bindings.load_button') }}
                    </x-filament::button>
                </div>
            </form>
        </x-filament::section>

        @if ($editing !== [])
            <form wire:submit="save" class="space-y-4">
                {{ $this->form }}

                @error ('data')
                    <p role="alert" class="text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
                @enderror

                @if (! $this->isReadOnly())
                    <div class="pt-2">
                        <x-filament::button type="submit">
                            {{ __('proxyma-filament::proxyma.common.save') }}
                        </x-filament::button>
                    </div>
                @endif
            </form>
        @endif
    </div>
</x-filament-panels::page>

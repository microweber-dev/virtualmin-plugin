<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="description">
            Defaults used when a webhook does not override them. Saved values apply on the next request.
        </x-slot>

        {{ $this->form }}
    </x-filament::section>
</x-filament-panels::page>

<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="description">
            KEY=VALUE pairs written into each install's .env, inside the marked block. Edits outside that block stay.
        </x-slot>

        {{ $this->form }}
    </x-filament::section>
</x-filament-panels::page>

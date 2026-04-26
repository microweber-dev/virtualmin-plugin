<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Microweber installation defaults</x-slot>
        <x-slot name="description">
            These values are used when the Virtualmin webhook payload
            doesn't override them. Saving here writes the
            <code>microweber_settings</code> table; the
            <code>MicroweberSettingsServiceProvider</code> merges the
            override into <code>config('virtualmin.*')</code> on the
            next request, so existing <code>config()</code> consumers
            transparently see the new value.
        </x-slot>

        {{ $this->form }}
    </x-filament::section>
</x-filament-panels::page>

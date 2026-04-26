<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Global env vars</x-slot>
        <x-slot name="description">
            Cluster-wide KEY=VALUE pairs that get rewritten into every
            install's <code>.env</code> file inside the
            <code>### MW_ENV_VARS_APPLY ###</code> markers. Per-install
            operator edits outside the markers are left untouched.
        </x-slot>

        {{ $this->form }}
    </x-filament::section>
</x-filament-panels::page>

<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Whitelabel branding</x-slot>
        <x-slot name="description">
            Edits the shared <code>branding_saas.json</code> that the
            vendor <code>MicroweberWhitelabelWebsiteApply</code> symlinks
            into every per-domain install. The JSON is the source of
            truth; the apply step is a cheap fan-out.
        </x-slot>

        {{ $this->form }}
    </x-filament::section>
</x-filament-panels::page>

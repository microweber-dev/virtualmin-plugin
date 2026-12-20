<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Shared Microweber tree</x-slot>
        <x-slot name="description">
            Per-domain installs symlink into this tree, so refreshing
            it propagates the new core / modules / templates to every
            install on the next reinstall pass.
        </x-slot>

        <dl style="margin:0; display:grid; grid-template-columns:10rem 1fr; gap:0.45rem 1rem; align-items:baseline;">
            <dt style="margin:0; font-size:0.85rem; opacity:0.7;">Path</dt>
            <dd style="margin:0;"><code>{{ $sharedPath }}</code></dd>
            <dt style="margin:0; font-size:0.85rem; opacity:0.7;">Detected version</dt>
            <dd style="margin:0;">{{ $sharedVersion ?: '— not present (run "Download / update shared tree")' }}</dd>
        </dl>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Release channel</x-slot>
        <x-slot name="description">
            Choose which Microweber release channel the next download
            will pull from. The vendor downloader supports two:
            <code>stable</code> (production) and <code>dev</code>
            (latest pre-release). The selection persists in the
            <code>microweber_settings</code> table and is also picked
            up by <code>php artisan microweber:download</code>.
        </x-slot>

        {{ $this->form }}
    </x-filament::section>
</x-filament-panels::page>

<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Shared Microweber tree</x-slot>
        <x-slot name="description">
            Per-domain installs symlink into this tree, so refreshing
            it propagates the new core / modules / templates to every
            install on the next reinstall pass.
        </x-slot>

        <dl class="grid grid-cols-1 gap-y-2 sm:grid-cols-2">
            <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">
                Path
            </dt>
            <dd class="text-sm text-gray-900 dark:text-gray-100">
                <code>{{ $sharedPath }}</code>
            </dd>

            <dt class="text-sm font-medium text-gray-500 dark:text-gray-400">
                Detected version
            </dt>
            <dd class="text-sm text-gray-900 dark:text-gray-100">
                {{ $sharedVersion ?: '— not present (run "Download / update shared tree")' }}
            </dd>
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

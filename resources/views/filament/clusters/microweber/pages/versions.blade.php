<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="description">
            Per-domain installs symlink into this tree. Refreshing it updates every install on the next reinstall.
        </x-slot>

        <dl class="grid grid-cols-1 gap-2 sm:grid-cols-[14rem_minmax(0,1fr)]">
            <dt class="text-sm font-medium text-gray-700 dark:text-gray-200">Path</dt>
            <dd class="font-mono text-xs break-all text-gray-900 dark:text-gray-100">{{ $sharedPath }}</dd>
            <dt class="text-sm font-medium text-gray-700 dark:text-gray-200">Detected version</dt>
            <dd class="text-sm text-gray-900 dark:text-gray-100">{{ $sharedVersion ?: 'Not present. Run Download shared tree.' }}</dd>
        </dl>
    </x-filament::section>

    <x-filament::section>
        <x-slot name="heading">Release channel</x-slot>
        <x-slot name="description">
            Stable is the production channel. Dev is the latest pre-release.
            The next download and <code>php artisan microweber:download</code> both use this choice.
        </x-slot>

        {{ $this->form }}
    </x-filament::section>
</x-filament-panels::page>

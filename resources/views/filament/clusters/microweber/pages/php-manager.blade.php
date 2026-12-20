<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="description">
            Select a domain to manage its PHP version, mode and php.ini.
            Each Apply button changes one thing.
        </x-slot>

        @if ($selectedDomain === null)
            <p class="rounded-lg border border-gray-300 p-4 leading-relaxed dark:border-gray-600">
                Select a domain to manage its PHP version, mode and php.ini.
                @if ($domains === [])
                    Virtualmin did not return any domains yet.
                @endif
            </p>
        @else
            <p class="text-sm text-gray-600 dark:text-gray-300">Current PHP for <strong>{{ $selectedDomain }}</strong></p>
            <div class="mt-3 flex flex-wrap gap-3">
                <div class="min-w-44 flex-1 rounded-lg border border-gray-300 p-3 dark:border-gray-600">
                    <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Version</div>
                    <span class="mt-1 block text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $currentVersion ?: '—' }}</span>
                </div>
                <div class="min-w-44 flex-1 rounded-lg border border-gray-300 p-3 dark:border-gray-600">
                    <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Mode</div>
                    <span class="mt-1 block text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $currentMode ?: '—' }}</span>
                </div>
                <div class="min-w-44 flex-1 rounded-lg border border-gray-300 p-3 dark:border-gray-600">
                    <div class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">php.ini lines</div>
                    <span class="mt-1 block text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $currentIni === '' ? '0' : count(\App\Filament\Clusters\Microweber\Pages\PhpManager::parseIni($currentIni)) }}</span>
                </div>
            </div>
            <pre class="mt-3 max-h-64 overflow-auto whitespace-pre-wrap break-words rounded-lg border border-gray-300 p-3 font-mono text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">{{ $currentIni !== '' ? $currentIni : 'No php.ini directives were read for this domain.' }}</pre>
        @endif

        {{ $this->form }}
    </x-filament::section>
</x-filament-panels::page>

<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">PHP manager</x-slot>
        <x-slot name="description">
            Per-domain PHP version, execution mode, and php.ini editor.
            Picks up the current state from <code>virtualmin
            list-domains --json</code> + <code>list-php-ini --multiline</code>;
            applies via <code>set-php-directory</code>,
            <code>modify-web --mode</code>, and
            <code>modify-php-ini</code>. Each form has its own
            "Apply" header action so you can change one thing at a
            time without affecting the others.
        </x-slot>

        <div class="text-sm text-gray-700 dark:text-gray-200 mb-4 space-y-1">
            <div>
                <span class="text-gray-500">Currently running on
                    @if ($selectedDomain)
                        <code>{{ $selectedDomain }}</code>:
                    @else
                        — no domain selected:
                    @endif
                </span>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2">
                <div class="px-3 py-2 rounded border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800">
                    <div class="text-xs font-medium text-gray-500 uppercase tracking-wide">Version</div>
                    <div class="font-mono">{{ $currentVersion ?: '—' }}</div>
                </div>
                <div class="px-3 py-2 rounded border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800">
                    <div class="text-xs font-medium text-gray-500 uppercase tracking-wide">Mode</div>
                    <div class="font-mono">{{ $currentMode ?: '—' }}</div>
                </div>
                <div class="px-3 py-2 rounded border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800">
                    <div class="text-xs font-medium text-gray-500 uppercase tracking-wide">php.ini directives</div>
                    <div class="font-mono">{{ count(\App\Filament\Clusters\Microweber\Pages\PhpManager::parseIni($currentIni)) }}</div>
                </div>
            </div>
        </div>

        {{ $this->form }}
    </x-filament::section>
</x-filament-panels::page>

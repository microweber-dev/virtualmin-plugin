<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Bulk maintenance</x-slot>
        <x-slot name="description">
            Each header action queues
            <code>App\Jobs\RunInstallationCommands</code> with the
            named command. The supervisor queue worker iterates every
            active <code>microweber_installations</code> row and runs
            the command as the row's <code>system_username</code>.
            One install's failure is logged but does NOT abort the
            batch — see <code>storage/logs/queue-worker.log</code>.
        </x-slot>
    </x-filament::section>
</x-filament-panels::page>

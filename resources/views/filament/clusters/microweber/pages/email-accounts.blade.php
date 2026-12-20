<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Domain</x-slot>
        <x-slot name="description">
            Mailboxes for one virtual server. Create uses
            <code>virtualmin create-user</code> with
            <code>--shell /dev/null</code> so the account is mail-only.
            Virtualmin has no <code>--mail-only</code> flag.
        </x-slot>

        @if ($domains === [])
            <p class="text-sm text-gray-600 dark:text-gray-300">
                No Virtualmin domains were returned.
                @if ($loadError)
                    {{ $loadError }}
                @endif
            </p>
        @else
            <label class="block text-sm font-medium text-gray-700 dark:text-gray-200" for="email-domain">
                Domain
            </label>
            <select id="email-domain"
                    wire:model.live="selectedDomain"
                    class="mt-1 block w-full max-w-md rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                @foreach ($domains as $domain)
                    <option value="{{ $domain }}">{{ $domain }}</option>
                @endforeach
            </select>
            @if ($loadError)
                <p class="mt-2 text-sm text-red-600 dark:text-red-400">{{ $loadError }}</p>
            @endif
        @endif
    </x-filament::section>

    @if ($selectedDomain)
        <x-filament::section>
            <x-slot name="heading">Mailboxes</x-slot>
            @if ($accounts === [])
                <p class="text-sm text-gray-600 dark:text-gray-300">No mailboxes on {{ $selectedDomain }}.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                        <thead class="bg-gray-50 dark:bg-gray-800">
                            <tr>
                                <th class="px-4 py-2 text-left font-semibold">Address</th>
                                <th class="px-4 py-2 text-left font-semibold">Quota</th>
                                <th class="px-4 py-2 text-left font-semibold">Usage</th>
                                <th class="px-4 py-2 text-left font-semibold">Actions</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                            @foreach ($accounts as $account)
                                <tr wire:key="mb-{{ $account['user'] }}">
                                    <td class="px-4 py-2">
                                        <div class="font-medium text-gray-900 dark:text-gray-100">{{ $account['address'] }}</div>
                                        @if ($account['real'] !== '')
                                            <div class="text-xs text-gray-500 dark:text-gray-400">{{ $account['real'] }}</div>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 font-mono text-xs text-gray-700 dark:text-gray-300">{{ $account['quota'] }}</td>
                                    <td class="px-4 py-2 font-mono text-xs text-gray-700 dark:text-gray-300">{{ $account['usage'] }}</td>
                                    <td class="px-4 py-2">
                                        <div class="flex gap-2">
                                            <button type="button"
                                                    wire:click="editMailbox(@js($account['user']))"
                                                    class="rounded border border-blue-300 bg-blue-50 px-2 py-1 text-xs font-medium text-blue-800 dark:border-blue-700 dark:bg-blue-950 dark:text-blue-100">
                                                Change password
                                            </button>
                                            <button type="button"
                                                    wire:click="deleteMailbox(@js($account['user']))"
                                                    wire:confirm="Delete mailbox {{ $account['address'] }}?"
                                                    class="rounded border border-red-300 bg-red-50 px-2 py-1 text-xs font-medium text-red-800 dark:border-red-700 dark:bg-red-950 dark:text-red-100">
                                                Delete
                                            </button>
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>

        <x-filament::section>
            <x-slot name="heading">Aliases</x-slot>
            @if ($aliases === [])
                <p class="text-sm text-gray-600 dark:text-gray-300">No aliases on {{ $selectedDomain }}.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                        <thead class="bg-gray-50 dark:bg-gray-800">
                            <tr>
                                <th class="px-4 py-2 text-left font-semibold">From</th>
                                <th class="px-4 py-2 text-left font-semibold">To</th>
                                <th class="px-4 py-2 text-left font-semibold"></th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                            @foreach ($aliases as $alias)
                                <tr wire:key="al-{{ $alias['from'] }}">
                                    <td class="px-4 py-2 font-mono text-xs text-gray-900 dark:text-gray-100">{{ $alias['from'] }}</td>
                                    <td class="px-4 py-2 text-gray-700 dark:text-gray-300">{{ $alias['to'] }}</td>
                                    <td class="px-4 py-2">
                                        <button type="button"
                                                wire:click="deleteAlias(@js($alias['from']))"
                                                wire:confirm="Delete alias {{ $alias['from'] }}?"
                                                class="rounded border border-red-300 bg-red-50 px-2 py-1 text-xs font-medium text-red-800 dark:border-red-700 dark:bg-red-950 dark:text-red-100">
                                            Delete
                                        </button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-filament::section>
    @endif
</x-filament-panels::page>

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
            <p style="margin:0; padding:0.85rem 1rem; border:1px solid #ced4da; border-radius:0.5rem; line-height:1.45;">
                No Virtualmin domains were returned. Pick a domain after Refresh once Virtualmin lists one.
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
                <p style="margin:0; padding:0.85rem 1rem; border:1px solid #ced4da; border-radius:0.5rem; line-height:1.45;">No mailboxes on {{ $selectedDomain }}. Use Create mailbox to add one.</p>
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
                                        <div style="display:flex; flex-wrap:wrap; gap:0.35rem; align-items:center;">
                                            <button type="button"
                                                    wire:click="editMailbox(@js($account['user']))"
                                                    style="padding:0.2rem 0.45rem; border:1px solid #9ec5fe; border-radius:0.35rem; background:#cfe2ff; color:#084298; font-size:0.75rem;">
                                                Change password
                                            </button>
                                            <button type="button"
                                                    wire:click="deleteMailbox(@js($account['user']))"
                                                    wire:confirm="Delete mailbox {{ $account['address'] }}?"
                                                    style="padding:0.2rem 0.45rem; border:1px solid #f1aeb5; border-radius:0.35rem; background:#f8d7da; color:#842029; font-size:0.75rem;">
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
                <p style="margin:0; padding:0.85rem 1rem; border:1px solid #ced4da; border-radius:0.5rem; line-height:1.45;">No aliases on {{ $selectedDomain }}. Use Create alias to add one.</p>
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
                                                style="padding:0.2rem 0.45rem; border:1px solid #f1aeb5; border-radius:0.35rem; background:#f8d7da; color:#842029; font-size:0.75rem;">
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

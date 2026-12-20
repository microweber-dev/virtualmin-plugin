<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Domain</x-slot>
        <x-slot name="description">
            Mailboxes for one virtual server. A new mailbox is mail-only (no shell).
        </x-slot>

        @if ($domains === [])
            <p class="rounded-lg border border-gray-300 p-4 leading-relaxed dark:border-gray-600">
                No Virtualmin domains were returned.
                @if ($loadError)
                    {{ $loadError }}
                @endif
            </p>
        @else
            <label class="block text-sm font-medium text-gray-800 dark:text-gray-100" for="email-domain">Domain</label>
            <select id="email-domain"
                    wire:model.live="selectedDomain"
                    class="mt-1 block w-full max-w-md rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                @foreach ($domains as $domain)
                    <option value="{{ $domain }}">{{ $domain }}</option>
                @endforeach
            </select>
            @if ($loadError)
                <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">{{ $loadError }}</p>
            @endif
        @endif
    </x-filament::section>

    @if ($selectedDomain)
        <x-filament::section>
            <x-slot name="heading">Mailboxes</x-slot>
            @if ($accounts === [])
                <p class="rounded-lg border border-gray-300 p-4 leading-relaxed dark:border-gray-600">No mailboxes on {{ $selectedDomain }}.</p>
            @else
                <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr>
                                <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Address</th>
                                <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Quota</th>
                                <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Usage</th>
                                <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($accounts as $account)
                                <tr wire:key="mb-{{ $account['user'] }}">
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">
                                        <div class="break-all">{{ $account['address'] }}</div>
                                        @if ($account['real'] !== '')
                                            <div class="text-sm text-gray-500 dark:text-gray-400">{{ $account['real'] }}</div>
                                        @endif
                                    </td>
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle font-mono text-xs break-all dark:border-gray-700">{{ $account['quota'] }}</td>
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle font-mono text-xs break-all dark:border-gray-700">{{ $account['usage'] }}</td>
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">
                                        <div class="flex flex-nowrap items-center gap-1.5">
                                            <button type="button"
                                                    wire:click="editMailbox(@js($account['user']))"
                                                    class="inline-flex size-8 shrink-0 items-center justify-center rounded-md bg-[#0d6efd] text-white"
                                                    aria-label="Change password for {{ $account['address'] }}"
                                                    title="Change password">
                                                @include('filament.partials.mw-icon', ['name' => 'key'])
                                                <span class="sr-only">Change password</span>
                                            </button>
                                            <button type="button"
                                                    wire:click="deleteMailbox(@js($account['user']))"
                                                    wire:confirm="Delete mailbox {{ $account['address'] }}?"
                                                    class="inline-flex size-8 shrink-0 items-center justify-center rounded-md border border-red-300 bg-white text-red-800 dark:border-red-900 dark:bg-gray-900 dark:text-red-200"
                                                    aria-label="Delete {{ $account['address'] }}"
                                                    title="Delete">
                                                @include('filament.partials.mw-icon', ['name' => 'trash'])
                                                <span class="sr-only">Delete</span>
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
                <p class="rounded-lg border border-gray-300 p-4 leading-relaxed dark:border-gray-600">No aliases on {{ $selectedDomain }}.</p>
            @else
                <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr>
                                <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">From</th>
                                <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">To</th>
                                <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($aliases as $alias)
                                <tr wire:key="al-{{ $alias['from'] }}">
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle font-mono text-xs break-all dark:border-gray-700">{{ $alias['from'] }}</td>
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle break-all dark:border-gray-700">{{ $alias['to'] }}</td>
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">
                                        <button type="button"
                                                wire:click="deleteAlias(@js($alias['from']))"
                                                wire:confirm="Delete alias {{ $alias['from'] }}?"
                                                class="inline-flex size-8 shrink-0 items-center justify-center rounded-md border border-red-300 bg-white text-red-800 dark:border-red-900 dark:bg-gray-900 dark:text-red-200"
                                                aria-label="Delete alias {{ $alias['from'] }}"
                                                title="Delete">
                                            @include('filament.partials.mw-icon', ['name' => 'trash'])
                                            <span class="sr-only">Delete</span>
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

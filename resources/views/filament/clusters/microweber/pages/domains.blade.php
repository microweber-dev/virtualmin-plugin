<x-filament-panels::page>
    @if (empty($rows))
        <x-filament::section>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                No Virtualmin domains returned by
                <code>virtualmin list-domains --name-only</code>.
                Either the CLI is unreachable or no virtual servers
                have been provisioned yet. Use the
                <strong>Create domain</strong> button above to provision
                the first one.
            </p>
        </x-filament::section>
    @else
        <x-filament::section>
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">
                    <thead class="bg-gray-50 dark:bg-gray-800">
                        <tr>
                            <th class="px-4 py-2 text-left font-semibold">Domain</th>
                            <th class="px-4 py-2 text-left font-semibold">Microweber</th>
                            <th class="px-4 py-2 text-left font-semibold">Install path</th>
                            <th class="px-4 py-2 text-left font-semibold">Admin</th>
                            <th class="px-4 py-2 text-left font-semibold">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="px-4 py-2 font-mono">
                                    {{ $row['domain'] }}
                                </td>
                                <td class="px-4 py-2">
                                    @php
                                        $styles = [
                                            \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_INSTALLED => 'bg-green-100 text-green-800',
                                            \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_DISABLED  => 'bg-yellow-100 text-yellow-800',
                                            \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_ERROR     => 'bg-red-100 text-red-800',
                                            \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_NONE      => 'bg-gray-100 text-gray-700',
                                        ];
                                        $style = $styles[$row['status']] ?? $styles[\App\Filament\Clusters\Microweber\Pages\Domains::STATUS_NONE];
                                    @endphp
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-xs font-medium {{ $style }}">
                                        {{ $row['status'] }}
                                    </span>
                                </td>
                                <td class="px-4 py-2 font-mono text-xs text-gray-600 dark:text-gray-400">
                                    {{ $row['installation']?->installation_path ?? '—' }}
                                </td>
                                <td class="px-4 py-2">
                                    @if ($row['installation'])
                                        <a href="{{ $row['installation']->admin_url }}"
                                           target="_blank"
                                           rel="noopener"
                                           class="text-primary-600 hover:text-primary-500 underline">
                                            open
                                        </a>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-4 py-2">
                                    {{-- Per-row management buttons. Disable/Enable are
                                         synchronous CLI calls (no FPM restart); Delete
                                         is queued because virtualmin delete-domain DOES
                                         restart php-fpm and would 502 a sync request. --}}
                                    <div class="flex items-center gap-2">
                                        <button type="button"
                                                wire:click="editDomain('{{ $row['domain'] }}')"
                                                wire:loading.attr="disabled"
                                                class="px-2 py-1 text-xs font-medium rounded border border-blue-300 bg-blue-50 hover:bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-100 dark:border-blue-700">
                                            Change
                                        </button>

                                        <button type="button"
                                                wire:click="generateDkim('{{ $row['domain'] }}')"
                                                wire:loading.attr="disabled"
                                                wire:confirm="Generate / re-issue DKIM signing key for {{ $row['domain'] }}? Updates DNS records too."
                                                class="px-2 py-1 text-xs font-medium rounded border border-purple-300 bg-purple-50 hover:bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-100 dark:border-purple-700">
                                            DKIM
                                        </button>

                                        @if ($row['status'] === \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_DISABLED)
                                            <button type="button"
                                                    wire:click="enableDomain('{{ $row['domain'] }}')"
                                                    wire:loading.attr="disabled"
                                                    class="px-2 py-1 text-xs font-medium rounded border border-green-300 bg-green-50 hover:bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-100 dark:border-green-700">
                                                Enable
                                            </button>
                                        @else
                                            <button type="button"
                                                    wire:click="disableDomain('{{ $row['domain'] }}')"
                                                    wire:loading.attr="disabled"
                                                    wire:confirm="Disable {{ $row['domain'] }}? Virtualmin will suspend the virtual server."
                                                    class="px-2 py-1 text-xs font-medium rounded border border-yellow-300 bg-yellow-50 hover:bg-yellow-100 text-yellow-800 dark:bg-yellow-900 dark:text-yellow-100 dark:border-yellow-700">
                                                Disable
                                            </button>
                                        @endif

                                        <button type="button"
                                                wire:click="deleteDomain('{{ $row['domain'] }}')"
                                                wire:loading.attr="disabled"
                                                wire:confirm="DELETE {{ $row['domain'] }}? This will run virtualmin delete-domain in a queue worker — the Virtualmin server, its /home dir, and the dashboard row will all be removed."
                                                class="px-2 py-1 text-xs font-medium rounded border border-red-300 bg-red-50 hover:bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-100 dark:border-red-700">
                                            Delete
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>

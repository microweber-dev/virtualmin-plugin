<x-filament-panels::page>
    @if (empty($rows))
        <x-filament::section>
            <p class="text-sm text-gray-600 dark:text-gray-400">
                No Virtualmin domains returned by
                <code>virtualmin list-domains --name-only</code>.
                Either the CLI is unreachable or no virtual servers
                have been provisioned yet.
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
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>

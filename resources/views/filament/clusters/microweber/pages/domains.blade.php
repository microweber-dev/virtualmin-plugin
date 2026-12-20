<x-filament-panels::page>
    @if (empty($rows))
        <x-filament::section>
            <p class="rounded-lg border border-gray-300 p-4 leading-relaxed dark:border-gray-600">
                No Virtualmin domains yet. Use <strong>Create domain</strong> to provision the first one.
                If domains already exist, the <code>virtualmin list-domains</code> command did not respond.
            </p>
        </x-filament::section>
    @else
        <x-filament::section>
            <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Domain</th>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Microweber</th>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Install path</th>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Admin</th>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            @php
                                $badges = [
                                    \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_INSTALLED => 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-100',
                                    \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_DISABLED => 'bg-amber-100 text-amber-900 dark:bg-amber-900 dark:text-amber-100',
                                    \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_ERROR => 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-100',
                                    \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_NONE => 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200',
                                ];
                                $badge = $badges[$row['status']] ?? $badges[\App\Filament\Clusters\Microweber\Pages\Domains::STATUS_NONE];
                                $domain = $row['domain'];
                            @endphp
                            <tr>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle font-mono text-xs break-all dark:border-gray-700">{{ $domain }}</td>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">
                                    <span class="inline-flex rounded-full px-2 py-0.5 text-xs font-semibold {{ $badge }}">{{ $row['status'] }}</span>
                                </td>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle font-mono text-xs break-all dark:border-gray-700">{{ $row['installation']?->installation_path ?? '—' }}</td>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">
                                    @if ($row['installation'])
                                        <a href="{{ $row['installation']->admin_url }}"
                                           class="text-[#0d6efd] underline dark:text-blue-300"
                                           target="_blank"
                                           rel="noopener">Open</a>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">
                                    <div class="flex flex-nowrap items-center gap-1.5">
                                        <button type="button"
                                                wire:click="editDomain('{{ $domain }}')"
                                                wire:loading.attr="disabled"
                                                class="inline-flex size-8 shrink-0 items-center justify-center rounded-md bg-[#0d6efd] text-white"
                                                aria-label="Change {{ $domain }}"
                                                title="Change">
                                            @include('filament.partials.mw-icon', ['name' => 'pencil'])
                                            <span class="sr-only">Change</span>
                                        </button>
                                        <button type="button"
                                                wire:click="generateDkim('{{ $domain }}')"
                                                wire:loading.attr="disabled"
                                                wire:confirm="Generate / re-issue DKIM signing key for {{ $domain }}? Updates DNS records too."
                                                class="inline-flex size-8 shrink-0 items-center justify-center rounded-md border border-gray-300 bg-white text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                                                aria-label="DKIM for {{ $domain }}"
                                                title="DKIM">
                                            @include('filament.partials.mw-icon', ['name' => 'key'])
                                            <span class="sr-only">DKIM</span>
                                        </button>
                                        @if ($row['status'] === \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_DISABLED)
                                            <button type="button"
                                                    wire:click="enableDomain('{{ $domain }}')"
                                                    wire:loading.attr="disabled"
                                                    class="inline-flex size-8 shrink-0 items-center justify-center rounded-md border border-gray-300 bg-white text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                                                    aria-label="Enable {{ $domain }}"
                                                    title="Enable">
                                                @include('filament.partials.mw-icon', ['name' => 'play'])
                                                <span class="sr-only">Enable</span>
                                            </button>
                                        @else
                                            <button type="button"
                                                    wire:click="disableDomain('{{ $domain }}')"
                                                    wire:loading.attr="disabled"
                                                    wire:confirm="Disable {{ $domain }}? Virtualmin will suspend the virtual server."
                                                    class="inline-flex size-8 shrink-0 items-center justify-center rounded-md border border-gray-300 bg-white text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                                                    aria-label="Disable {{ $domain }}"
                                                    title="Disable">
                                                @include('filament.partials.mw-icon', ['name' => 'pause'])
                                                <span class="sr-only">Disable</span>
                                            </button>
                                        @endif
                                        <button type="button"
                                                wire:click="deleteDomain('{{ $domain }}')"
                                                wire:loading.attr="disabled"
                                                wire:confirm="DELETE {{ $domain }}? This will run virtualmin delete-domain in a queue worker — the Virtualmin server, its /home dir, and the dashboard row will all be removed."
                                                class="inline-flex size-8 shrink-0 items-center justify-center rounded-md border border-red-300 bg-white text-red-800 dark:border-red-900 dark:bg-gray-900 dark:text-red-200"
                                                aria-label="Delete {{ $domain }}"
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
        </x-filament::section>
    @endif
</x-filament-panels::page>

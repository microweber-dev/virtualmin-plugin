<x-filament-panels::page>
    @if (empty($rows))
        <x-filament::section>
            <p style="margin:0; padding:0.85rem 1rem; border:1px solid #ced4da; border-radius:0.5rem; line-height:1.45;">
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
            <div style="overflow-x:auto;">
                <table style="width:100%; border-collapse:collapse; font-size:0.9rem;">
                    <thead>
                        <tr>
                            <th style="padding:0.5rem 0.75rem; text-align:left; font-weight:600;">Domain</th>
                            <th style="padding:0.5rem 0.75rem; text-align:left; font-weight:600;">Microweber</th>
                            <th style="padding:0.5rem 0.75rem; text-align:left; font-weight:600;">Install path</th>
                            <th style="padding:0.5rem 0.75rem; text-align:left; font-weight:600;">Admin</th>
                            <th style="padding:0.5rem 0.75rem; text-align:left; font-weight:600;">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr style="border-top:1px solid #dee2e6;">
                                <td style="padding:0.5rem 0.75rem; font-family:ui-monospace, SFMono-Regular, Menlo, monospace;">
                                    {{ $row['domain'] }}
                                </td>
                                <td style="padding:0.5rem 0.75rem;">
                                    @php
                                        $badgeColors = [
                                            \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_INSTALLED => 'background:#d1e7dd; color:#0f5132;',
                                            \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_DISABLED => 'background:#fff3cd; color:#664d03;',
                                            \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_ERROR => 'background:#f8d7da; color:#842029;',
                                            \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_NONE => 'background:#e9ecef; color:#495057;',
                                        ];
                                        $badge = $badgeColors[$row['status']] ?? $badgeColors[\App\Filament\Clusters\Microweber\Pages\Domains::STATUS_NONE];
                                    @endphp
                                    <span style="display:inline-block; padding:0.1rem 0.45rem; border-radius:999px; font-size:0.75rem; font-weight:600; {{ $badge }}">
                                        {{ $row['status'] }}
                                    </span>
                                </td>
                                <td style="padding:0.5rem 0.75rem; font-family:ui-monospace, SFMono-Regular, Menlo, monospace; font-size:0.75rem;">
                                    {{ $row['installation']?->installation_path ?? '—' }}
                                </td>
                                <td style="padding:0.5rem 0.75rem;">
                                    @if ($row['installation'])
                                        <a href="{{ $row['installation']->admin_url }}"
                                           target="_blank"
                                           rel="noopener"
                                           style="color:#0d6efd; text-decoration:underline;">
                                            open
                                        </a>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td style="padding:0.5rem 0.75rem;">
                                    <div style="display:flex; flex-wrap:wrap; gap:0.35rem; align-items:center;">
                                        <button type="button"
                                                wire:click="editDomain('{{ $row['domain'] }}')"
                                                wire:loading.attr="disabled"
                                                title="Change {{ $row['domain'] }}"
                                                style="display:inline-flex; align-items:center; padding:0.25rem 0.55rem; font-size:0.75rem; font-weight:600; border-radius:0.375rem; border:1px solid #9ec5fe; background:#cfe2ff; color:#084298; white-space:nowrap;">
                                            Change
                                        </button>

                                        <button type="button"
                                                wire:click="generateDkim('{{ $row['domain'] }}')"
                                                wire:loading.attr="disabled"
                                                wire:confirm="Generate / re-issue DKIM signing key for {{ $row['domain'] }}? Updates DNS records too."
                                                title="DKIM for {{ $row['domain'] }}"
                                                style="display:inline-flex; align-items:center; padding:0.25rem 0.55rem; font-size:0.75rem; font-weight:600; border-radius:0.375rem; border:1px solid #d0bfff; background:#e5dbff; color:#5f3dc4; white-space:nowrap;">
                                            DKIM
                                        </button>

                                        @if ($row['status'] === \App\Filament\Clusters\Microweber\Pages\Domains::STATUS_DISABLED)
                                            <button type="button"
                                                    wire:click="enableDomain('{{ $row['domain'] }}')"
                                                    wire:loading.attr="disabled"
                                                    title="Enable {{ $row['domain'] }}"
                                                    style="display:inline-flex; align-items:center; padding:0.25rem 0.55rem; font-size:0.75rem; font-weight:600; border-radius:0.375rem; border:1px solid #a3cfbb; background:#d1e7dd; color:#0f5132; white-space:nowrap;">
                                                Enable
                                            </button>
                                        @else
                                            <button type="button"
                                                    wire:click="disableDomain('{{ $row['domain'] }}')"
                                                    wire:loading.attr="disabled"
                                                    wire:confirm="Disable {{ $row['domain'] }}? Virtualmin will suspend the virtual server."
                                                    title="Disable {{ $row['domain'] }}"
                                                    style="display:inline-flex; align-items:center; padding:0.25rem 0.55rem; font-size:0.75rem; font-weight:600; border-radius:0.375rem; border:1px solid #ffe69c; background:#fff3cd; color:#664d03; white-space:nowrap;">
                                                Disable
                                            </button>
                                        @endif

                                        <button type="button"
                                                wire:click="deleteDomain('{{ $row['domain'] }}')"
                                                wire:loading.attr="disabled"
                                                wire:confirm="DELETE {{ $row['domain'] }}? This will run virtualmin delete-domain in a queue worker — the Virtualmin server, its /home dir, and the dashboard row will all be removed."
                                                title="Delete {{ $row['domain'] }}"
                                                style="display:inline-flex; align-items:center; padding:0.25rem 0.55rem; font-size:0.75rem; font-weight:600; border-radius:0.375rem; border:1px solid #f1aeb5; background:#f8d7da; color:#842029; white-space:nowrap;">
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

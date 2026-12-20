<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">File browser</x-slot>
        <x-slot name="description">
            Browse and edit any text file under one Microweber install's
            tree. Sandboxed to the install root — paths that escape via
            <code>..</code>, absolute paths, or symlinks are rejected
            by <code>InstallationFileBrowser::resolveSandboxed()</code>.
            Binary files refuse to load; files larger than 1 MiB
            refuse to load. Saves go through an atomic
            <code>tmp → chown → mv</code> chain so a half-write
            never reaches the running site.
        </x-slot>

        {{ $this->form }}

        @if ($installations === [])
            <p style="margin:0.75rem 0 0; padding:0.85rem 1rem; border:1px solid #ced4da; border-radius:0.5rem; line-height:1.45;">
                Select an installation to browse its files. No installations are registered yet.
            </p>
        @endif

        @if ($installationId !== null)
            <div class="mt-6">
                <div class="text-sm text-gray-500 dark:text-gray-400 mb-2">
                    {{ $currentDir === '' ? 'Install root' : $currentDir }}
                </div>

                <div class="overflow-x-auto">
                    <table class="min-w-full divide-y divide-gray-200 dark:divide-gray-700 text-sm">
                        <thead class="bg-gray-50 dark:bg-gray-800">
                            <tr>
                                <th class="px-4 py-2 text-left font-semibold w-3/4">Name</th>
                                <th class="px-4 py-2 text-left font-semibold">Size</th>
                                <th class="px-4 py-2 text-left font-semibold">Modified</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                            @if ($currentDir !== '')
                                <tr>
                                    <td class="px-4 py-2 font-mono">
                                        <button type="button"
                                                wire:click="navigateInto('..')"
                                                style="padding:0; border:0; background:transparent; color:#0d6efd; text-decoration:underline; cursor:pointer;">
                                            ../  (parent)
                                        </button>
                                    </td>
                                    <td></td>
                                    <td></td>
                                </tr>
                            @endif

                            @foreach ($rows as $row)
                                <tr>
                                    <td class="px-4 py-2 font-mono">
                                        @if ($row['type'] === 'dir')
                                            <button type="button"
                                                    wire:click="navigateInto('{{ addslashes($row['name']) }}')"
                                                    style="padding:0; border:0; background:transparent; color:#0d6efd; cursor:pointer;">
                                                📁 {{ $row['name'] }}/
                                            </button>
                                        @elseif ($row['type'] === 'link')
                                            <span class="text-gray-500">🔗 {{ $row['name'] }} (symlink — not editable here)</span>
                                        @else
                                            <button type="button"
                                                    wire:click="openFile('{{ addslashes($row['name']) }}')"
                                                    style="padding:0; border:0; background:transparent; color:#0d6efd; cursor:pointer;">
                                                📄 {{ $row['name'] }}
                                            </button>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-gray-600 dark:text-gray-400 text-xs">
                                        @if ($row['type'] === 'file')
                                            {{ number_format($row['size']) }} B
                                        @endif
                                    </td>
                                    <td class="px-4 py-2 text-gray-600 dark:text-gray-400 text-xs">
                                        @if ($row['modified'] > 0)
                                            {{ date('Y-m-d H:i', $row['modified']) }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach

                            @if (empty($rows) && $currentDir === '')
                                <tr>
                                    <td colspan="3" style="padding:0.85rem 1rem; text-align:center;">
                                        No installation selected, or the install root is empty.
                                    </td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>

                @if ($editingFile !== null)
                    <div style="margin-top:0.5rem; display:flex; align-items:center; gap:0.35rem;">
                        <button type="button"
                                wire:click="closeFile"
                                style="padding:0.2rem 0.45rem; border:1px solid #ced4da; border-radius:0.35rem; background:#f8f9fa; font-size:0.75rem;">
                            Close file
                        </button>
                    </div>
                @endif
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>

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
                                                class="text-primary-600 hover:text-primary-500 underline">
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
                                                    class="text-primary-600 hover:text-primary-500">
                                                📁 {{ $row['name'] }}/
                                            </button>
                                        @elseif ($row['type'] === 'link')
                                            <span class="text-gray-500">🔗 {{ $row['name'] }} (symlink — not editable here)</span>
                                        @else
                                            <button type="button"
                                                    wire:click="openFile('{{ addslashes($row['name']) }}')"
                                                    class="text-primary-600 hover:text-primary-500">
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
                                    <td colspan="3" class="px-4 py-3 text-center text-gray-500 italic">
                                        No installation selected, or the install root is empty.
                                    </td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>

                @if ($editingFile !== null)
                    <div class="mt-2 flex items-center gap-2">
                        <button type="button"
                                wire:click="closeFile"
                                class="px-2 py-1 text-xs font-medium rounded border border-gray-300 bg-gray-50 hover:bg-gray-100 text-gray-800 dark:bg-gray-900 dark:text-gray-100 dark:border-gray-700">
                            Close file
                        </button>
                    </div>
                @endif
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>

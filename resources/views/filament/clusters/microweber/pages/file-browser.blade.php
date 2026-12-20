<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="description">
            Text files inside one install. Paths that leave the install, symlinks, binaries, and files over 1 MiB are refused.
        </x-slot>

        {{ $this->form }}

        @if ($installationId !== null)
            <div class="mt-4">
                <p class="font-mono text-xs break-all text-gray-700 dark:text-gray-200">{{ $currentDir === '' ? 'Install root' : $currentDir }}</p>

                <div class="mt-3 overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                    <table class="w-full border-collapse text-sm">
                        <thead>
                            <tr>
                                <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Name</th>
                                <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Size</th>
                                <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Modified</th>
                            </tr>
                        </thead>
                        <tbody>
                            @if ($currentDir !== '')
                                <tr>
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">
                                        <button type="button"
                                                wire:click="navigateInto('..')"
                                                class="text-[#0d6efd] underline dark:text-blue-300">
                                            Parent folder
                                        </button>
                                    </td>
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700"></td>
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700"></td>
                                </tr>
                            @endif

                            @foreach ($rows as $row)
                                <tr>
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle font-mono text-xs break-all dark:border-gray-700">
                                        @if ($row['type'] === 'dir')
                                            <button type="button"
                                                    wire:click="navigateInto('{{ addslashes($row['name']) }}')"
                                                    class="inline-flex items-center gap-1.5 text-[#0d6efd] underline dark:text-blue-300">
                                                @include('filament.partials.mw-icon', ['name' => 'folder'])
                                                {{ $row['name'] }}/
                                            </button>
                                        @elseif ($row['type'] === 'link')
                                            <span class="text-sm text-gray-500 dark:text-gray-400">{{ $row['name'] }} (symlink, not editable)</span>
                                        @else
                                            <button type="button"
                                                    wire:click="openFile('{{ addslashes($row['name']) }}')"
                                                    class="inline-flex items-center gap-1.5 text-[#0d6efd] underline dark:text-blue-300">
                                                @include('filament.partials.mw-icon', ['name' => 'file'])
                                                {{ $row['name'] }}
                                            </button>
                                        @endif
                                    </td>
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle text-sm text-gray-500 whitespace-nowrap dark:border-gray-700 dark:text-gray-400">
                                        @if ($row['type'] === 'file')
                                            {{ number_format($row['size']) }} B
                                        @endif
                                    </td>
                                    <td class="border-b border-gray-200 px-3 py-2 align-middle text-sm text-gray-500 whitespace-nowrap dark:border-gray-700 dark:text-gray-400">
                                        @if ($row['modified'] > 0)
                                            {{ date('Y-m-d H:i', $row['modified']) }}
                                        @endif
                                    </td>
                                </tr>
                            @endforeach

                            @if (empty($rows) && $currentDir === '')
                                <tr>
                                    <td colspan="3" class="border-b border-gray-200 px-3 py-2 dark:border-gray-700">
                                        <p class="rounded-lg border border-gray-300 p-4 leading-relaxed dark:border-gray-600">No installation selected, or the install root is empty.</p>
                                    </td>
                                </tr>
                            @endif
                        </tbody>
                    </table>
                </div>

                @if ($editingFile !== null)
                    <p class="mt-3 text-sm text-gray-600 dark:text-gray-300">
                        <button type="button" wire:click="closeFile" class="text-[#0d6efd] underline dark:text-blue-300">Close file</button>
                    </p>
                @endif
            </div>
        @else
            <p class="rounded-lg border border-gray-300 p-4 leading-relaxed dark:border-gray-600">Select an installation to browse its files.</p>
        @endif
    </x-filament::section>
</x-filament-panels::page>

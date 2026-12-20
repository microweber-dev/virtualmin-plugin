<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="description">
            Name and alias come from each module's module.json. Version comes from composer.json when it has one.
            <span class="mt-1 block break-all font-mono text-xs text-gray-600 dark:text-gray-300">{{ $modulesRoot }}</span>
        </x-slot>

        @if ($rows === [])
            <p class="rounded-lg border border-gray-300 p-4 leading-relaxed dark:border-gray-600">No modules found at that path.</p>
        @else
            <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Module</th>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Alias</th>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Version</th>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Description</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">{{ $row['name'] }}</td>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle font-mono text-xs break-all dark:border-gray-700">{{ $row['alias'] !== '' ? $row['alias'] : '—' }}</td>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle font-mono text-xs break-all dark:border-gray-700">{{ $row['version'] }}</td>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">{{ $row['description'] !== '' ? $row['description'] : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>

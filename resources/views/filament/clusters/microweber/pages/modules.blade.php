<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Shared modules</x-slot>
        <x-slot name="description">
            Directories under <code class="break-all">{{ $modulesRoot }}</code>.
            Name and alias come from each module's module.json. Version comes from composer.json when it has one.
        </x-slot>

        @if ($rows === [])
            <p style="margin:0; padding:0.85rem 1rem; border:1px solid #ced4da; border-radius:0.5rem; line-height:1.45;">
                No modules found at that path.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                    <thead class="bg-gray-50 dark:bg-gray-800">
                        <tr>
                            <th class="px-4 py-2 text-left font-semibold">Module</th>
                            <th class="px-4 py-2 text-left font-semibold">Alias</th>
                            <th class="px-4 py-2 text-left font-semibold">Version</th>
                            <th class="px-4 py-2 text-left font-semibold">Description</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="px-4 py-2 font-medium text-gray-900 dark:text-gray-100">{{ $row['name'] }}</td>
                                <td class="px-4 py-2 font-mono text-xs text-gray-700 dark:text-gray-300">{{ $row['alias'] !== '' ? $row['alias'] : '—' }}</td>
                                <td class="px-4 py-2 font-mono text-xs text-gray-700 dark:text-gray-300">{{ $row['version'] }}</td>
                                <td class="px-4 py-2 text-gray-600 dark:text-gray-300">{{ $row['description'] !== '' ? $row['description'] : '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>

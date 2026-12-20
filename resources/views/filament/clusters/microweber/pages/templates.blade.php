<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Shared templates</x-slot>
        <x-slot name="description">
            Directories under <code class="break-all">{{ $templatesRoot }}</code>.
            Published means <code>public/templates/&lt;slug&gt;</code> exists in the same shared tree.
            Backup folders named <code>*.real-*</code> are skipped.
        </x-slot>

        @if ($rows === [])
            <p class="text-sm text-gray-600 dark:text-gray-300">
                No templates found. Run Update templates, or check that the shared path is mounted.
            </p>
        @else
            <div class="overflow-x-auto">
                <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                    <thead class="bg-gray-50 dark:bg-gray-800">
                        <tr>
                            <th class="px-4 py-2 text-left font-semibold">Template</th>
                            <th class="px-4 py-2 text-left font-semibold">Version</th>
                            <th class="px-4 py-2 text-left font-semibold">Published</th>
                            <th class="px-4 py-2 text-left font-semibold">Preview</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-gray-700">
                        @foreach ($rows as $row)
                            <tr>
                                <td class="px-4 py-2 font-medium text-gray-900 dark:text-gray-100">{{ $row['name'] }}</td>
                                <td class="px-4 py-2 font-mono text-xs text-gray-700 dark:text-gray-300">{{ $row['version'] }}</td>
                                <td class="px-4 py-2">
                                    @if ($row['published'])
                                        <span class="inline-flex rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800 dark:bg-green-900 dark:text-green-100">yes</span>
                                    @else
                                        <span class="inline-flex rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700 dark:bg-gray-800 dark:text-gray-200">no</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2">
                                    @if ($row['has_thumbnail'])
                                        <img src="{{ route('shared-tree.preview', ['name' => $row['name']]) }}"
                                             alt="{{ $row['name'] }} screenshot"
                                             class="h-16 w-auto max-w-[8rem] rounded border border-gray-200 object-cover object-top dark:border-gray-600">
                                    @else
                                        <span class="text-gray-500 dark:text-gray-400">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </x-filament::section>
</x-filament-panels::page>

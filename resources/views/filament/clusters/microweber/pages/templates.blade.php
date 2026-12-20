{{-- Fixed box so a full-page screenshot cannot stretch the row.
     The panel theme (resources/css/filament/admin/theme.css) compiles
     utility classes in this view. The box itself stays plain CSS so
     its size does not depend on a utility. --}}
<style>
    .mw-template-thumb {
        display: inline-block;
        width: 180px;
        height: 108px;
        overflow: hidden;
        border-radius: 6px;
        border: 1px solid #cbd5e1;
        background: #f8fafc;
        line-height: 0;
        vertical-align: middle;
    }

    .dark .mw-template-thumb {
        border-color: #475569;
        background: #0f172a;
    }

    .mw-template-thumb img {
        display: block;
        width: 180px;
        height: 108px;
        max-width: 180px;
        max-height: 108px;
        object-fit: cover;
        object-position: top center;
    }
</style>

<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">Shared templates</x-slot>
        <x-slot name="description">
            Directories under <code class="break-all">{{ $templatesRoot }}</code>.
            Published means <code>public/templates/&lt;slug&gt;</code> exists in the same shared tree.
            Backup folders named <code>*.real-*</code> are skipped.
        </x-slot>

        @if ($rows === [])
            <p class="max-h-[32rem] rounded-lg bg-white text-sm text-gray-600 dark:bg-gray-900 dark:text-gray-300">
                No templates found. Run Update templates, or check that the shared path is mounted.
            </p>
        @else
            <div class="max-h-[32rem] overflow-x-auto rounded-lg bg-white dark:bg-gray-900">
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
                                        <a href="{{ route('shared-tree.preview', ['name' => $row['name']]) }}"
                                           class="mw-template-thumb"
                                           target="_blank"
                                           rel="noopener"
                                           title="Open the full screenshot">
                                            <img src="{{ route('shared-tree.preview', ['name' => $row['name']]) }}"
                                                 alt="{{ $row['name'] }} screenshot"
                                                 width="180"
                                                 height="108">
                                        </a>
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

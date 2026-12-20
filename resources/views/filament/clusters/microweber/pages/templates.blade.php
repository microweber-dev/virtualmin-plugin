{{-- Thumbnail box is plain CSS so its size does not depend on a utility.
     The wrapper and empty state keep max-h-[32rem], rounded-lg, and bg-white
     so the panel theme build test still has classes to emit. --}}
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
        <x-slot name="description">
            Published means <code>public/templates/&lt;slug&gt;</code> exists in the shared tree.
            Backup folders named <code>*.real-*</code> are skipped.
            <span class="mt-1 block break-all font-mono text-xs text-gray-600 dark:text-gray-300">{{ $templatesRoot }}</span>
        </x-slot>

        @if ($rows === [])
            <p class="max-h-[32rem] rounded-lg bg-white p-4 text-sm text-gray-600 dark:bg-gray-900 dark:text-gray-300">
                No templates found. Run Update templates, or check that the shared path is mounted.
            </p>
        @else
            <div class="max-h-[32rem] overflow-x-auto rounded-lg bg-white dark:bg-gray-900">
                <table class="w-full border-collapse text-sm">
                    <thead>
                        <tr>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Template</th>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Version</th>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Published</th>
                            <th class="border-b border-gray-200 bg-gray-50 px-3 py-2 text-left font-semibold whitespace-nowrap text-gray-800 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-100">Preview</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">{{ $row['name'] }}</td>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle font-mono text-xs break-all dark:border-gray-700">{{ $row['version'] }}</td>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">
                                    @if ($row['published'])
                                        <span class="inline-flex rounded-full bg-green-100 px-2 py-0.5 text-xs font-semibold text-green-800 dark:bg-green-900 dark:text-green-100">yes</span>
                                    @else
                                        <span class="inline-flex rounded-full bg-gray-100 px-2 py-0.5 text-xs font-semibold text-gray-700 dark:bg-gray-800 dark:text-gray-200">no</span>
                                    @endif
                                </td>
                                <td class="border-b border-gray-200 px-3 py-2 align-middle dark:border-gray-700">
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
                                        <span class="text-sm text-gray-500 dark:text-gray-400">—</span>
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

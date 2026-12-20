<x-filament-panels::page>
    <x-filament::section>
        <x-slot name="heading">PHP manager</x-slot>
        <x-slot name="description">
            Select a domain to manage its PHP version, mode and php.ini.
            Apply uses the header buttons, one change at a time.
        </x-slot>

        @if ($selectedDomain === null)
            <p style="margin:0; padding:0.85rem 1rem; border:1px solid #ced4da; border-radius:0.5rem; line-height:1.45;">
                Select a domain to manage its PHP version, mode and php.ini.
                @if ($domains === [])
                    Virtualmin did not return any domains yet.
                @endif
            </p>
        @else
            <div style="margin-bottom:1rem;">
                <p style="margin:0 0 0.6rem; line-height:1.45;">
                    Current PHP for <strong>{{ $selectedDomain }}</strong>
                </p>
                <div style="display:flex; flex-wrap:wrap; gap:0.75rem;">
                    <div style="flex:1 1 12rem; padding:0.75rem 1rem; border:1px solid #ced4da; border-radius:0.5rem;">
                        <div style="font-size:0.75rem; letter-spacing:0.04em; text-transform:uppercase; opacity:0.7;">Version</div>
                        <div style="font-family:ui-monospace, SFMono-Regular, Menlo, monospace; font-size:1.05rem; margin-top:0.2rem;">{{ $currentVersion ?: '—' }}</div>
                    </div>
                    <div style="flex:1 1 12rem; padding:0.75rem 1rem; border:1px solid #ced4da; border-radius:0.5rem;">
                        <div style="font-size:0.75rem; letter-spacing:0.04em; text-transform:uppercase; opacity:0.7;">Mode</div>
                        <div style="font-family:ui-monospace, SFMono-Regular, Menlo, monospace; font-size:1.05rem; margin-top:0.2rem;">{{ $currentMode ?: '—' }}</div>
                    </div>
                    <div style="flex:1 1 12rem; padding:0.75rem 1rem; border:1px solid #ced4da; border-radius:0.5rem;">
                        <div style="font-size:0.75rem; letter-spacing:0.04em; text-transform:uppercase; opacity:0.7;">php.ini lines</div>
                        <div style="font-family:ui-monospace, SFMono-Regular, Menlo, monospace; font-size:1.05rem; margin-top:0.2rem;">{{ $currentIni === '' ? '0' : count(\App\Filament\Clusters\Microweber\Pages\PhpManager::parseIni($currentIni)) }}</div>
                    </div>
                </div>
                <pre style="margin:0.75rem 0 0; padding:0.75rem 1rem; border:1px solid #ced4da; border-radius:0.5rem; font-family:ui-monospace, SFMono-Regular, Menlo, monospace; font-size:0.85rem; white-space:pre-wrap; line-height:1.45;">{{ $currentIni !== '' ? $currentIni : 'No php.ini directives were read for this domain.' }}</pre>
            </div>
        @endif

        {{ $this->form }}
    </x-filament::section>
</x-filament-panels::page>

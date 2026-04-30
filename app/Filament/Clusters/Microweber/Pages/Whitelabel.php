<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Jobs\ApplyWhitelabelToWebsites;
use App\Jobs\ApplyWhmcsConnectorToWebsites;
use App\Models\Setting;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Process;
use UnitEnum;

/**
 * Microweber → Whitelabel — operator-facing editor for the
 * shared `branding_saas.json` that drives every install's
 * brand name, favicon, logos, support links and marketplace
 * config.
 *
 * Two editing modes layered on the same underlying file:
 *
 *   1. **Structured fields** (the common case). Brand name,
 *      license key, favicon URL, logo URL, support URL,
 *      marketplace URL. On Save, these are merged INTO the JSON
 *      so a structured edit never wipes out the operator's
 *      existing custom keys.
 *
 *   2. **Raw JSON textarea** (advanced). For uncommon keys not
 *      surfaced as structured fields. Operators paste arbitrary
 *      JSON; the structured fields override the matching keys
 *      on Save (structured wins on conflict).
 *
 * Storage: written to `<shared>/storage/branding_saas.json`
 * (default `/usr/share/microweber/latest/storage/branding_saas.json`).
 * The vendor `MicroweberWhitelabelWebsiteApply::apply()` then
 * symlinks that file into every per-install storage dir, so the
 * write is the source of truth and `apply` is the cheap fan-out.
 *
 * On Save:
 *   1. Parse the textarea (validates JSON, refuses garbage)
 *   2. Overlay non-empty structured fields on top
 *   3. Atomic write (tmp + rename) so a crashed FPM doesn't leave
 *      a half-written file the running sites would choke on
 *   4. Dispatch ApplyWhitelabelToWebsites
 */
class Whitelabel extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-paint-brush';

    protected static string|UnitEnum|null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Whitelabel';

    protected static ?string $title = 'Whitelabel branding';

    protected static ?int $navigationSort = 50;

    protected string $view = 'filament.clusters.microweber.pages.whitelabel';

    public ?array $data = [];

    /**
     * Structured field name → JSON key in branding_saas.json.
     * Form fields use the left-hand side; the JSON file uses the
     * right-hand side. The mapping is the source of truth used by
     * both `mount()` (decode → form) and `save()` (form → encode).
     */
    public const STRUCTURED_FIELDS = [
        'brand_name' => 'brand_name',
        'license_key' => 'license_key',
        'favicon_url' => 'favicon',
        'logo_url' => 'logo',
        'support_url' => 'support_url',
        'marketplace_url' => 'marketplace_url',
    ];

    public function mount(): void
    {
        $raw = self::readBrandingJson();
        $decoded = self::tryDecode($raw) ?? [];

        $fill = ['branding_json' => $raw];
        foreach (self::STRUCTURED_FIELDS as $field => $jsonKey) {
            $fill[$field] = (string) ($decoded[$jsonKey] ?? '');
        }

        // SaaS / WHMCS connector URL — separate Setting because the
        // vendor MicroweberWhmcsConnector writes to a DIFFERENT file
        // (<install>/userfiles/modules/whmcs-connector/settings.json),
        // not to branding_saas.json.
        $fill['whmcs_url'] = (string) (Setting::get(ApplyWhmcsConnectorToWebsites::SETTING_KEY, '') ?? '');

        $this->form->fill($fill);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Brand identity')
                    ->description('Common branding fields. Saved into the same branding_saas.json the raw editor below shows; structured-field values win on conflict.')
                    ->schema([
                        TextInput::make('brand_name')
                            ->label('Brand name')
                            ->placeholder('Microweber')
                            ->maxLength(255),
                        TextInput::make('license_key')
                            ->label('License key')
                            ->placeholder('XXXX-XXXX-XXXX-XXXX')
                            ->helperText('Stored verbatim in branding_saas.json under the "license_key" key. The key is sent to the MW package server by the install pipeline.')
                            ->maxLength(255),
                        TextInput::make('favicon_url')
                            ->label('Favicon URL')
                            ->placeholder('https://example.com/favicon.png')
                            ->url()
                            ->maxLength(500),
                        TextInput::make('logo_url')
                            ->label('Logo URL')
                            ->placeholder('https://example.com/logo.svg')
                            ->url()
                            ->maxLength(500),
                        TextInput::make('support_url')
                            ->label('Support URL')
                            ->placeholder('https://example.com/support')
                            ->url()
                            ->maxLength(500),
                        TextInput::make('marketplace_url')
                            ->label('Marketplace URL')
                            ->placeholder('https://example.com/marketplace')
                            ->url()
                            ->maxLength(500),
                    ])
                    ->columns(2),

                Section::make('SaaS / WHMCS connector')
                    ->description('Sets the URL of your WHMCS billing / Microweber-SaaS instance. On Save, writes <install>/userfiles/modules/whmcs-connector/settings.json into every install via the vendor MicroweberWhmcsConnector. Stored in the microweber_settings table under key `'.ApplyWhmcsConnectorToWebsites::SETTING_KEY.'`.')
                    ->schema([
                        TextInput::make('whmcs_url')
                            ->label('WHMCS / SaaS URL')
                            ->placeholder('https://billing.example.com')
                            ->url()
                            ->maxLength(500),
                    ]),

                Section::make('Raw branding_saas.json')
                    ->description('Advanced. Anything you put here is parsed first; structured fields above are then merged on top (structured wins on conflict). Saved to '.self::brandingPath().' and symlinked into every install on Save.')
                    ->collapsed()
                    ->schema([
                        Textarea::make('branding_json')
                            ->label('branding_saas.json')
                            ->rows(20)
                            ->autosize(false)
                            ->extraInputAttributes(['style' => 'font-family: monospace;']),
                    ]),
            ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();

        // 1. Parse the raw textarea first so we keep any custom keys.
        $raw = trim((string) ($state['branding_json'] ?? '')) ?: '{}';
        $decoded = self::tryDecode($raw);
        if ($decoded === null) {
            Notification::make()
                ->title('Invalid raw JSON')
                ->body('Save aborted: '.json_last_error_msg())
                ->danger()
                ->send();

            return;
        }

        // 2. Overlay non-empty structured field values on top.
        foreach (self::STRUCTURED_FIELDS as $field => $jsonKey) {
            $value = trim((string) ($state[$field] ?? ''));
            if ($value !== '') {
                $decoded[$jsonKey] = $value;
            }
        }

        $merged = json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($merged === false) {
            Notification::make()
                ->title('Failed to encode merged JSON')
                ->body(json_last_error_msg())
                ->danger()
                ->send();

            return;
        }

        try {
            self::writeBrandingJsonAtomic($merged);
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Failed to write branding_saas.json')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        ApplyWhitelabelToWebsites::dispatch();

        // Also persist + apply the WHMCS URL on Save. Stored as its
        // own Setting because the connector writes a different file
        // (settings.json under userfiles/modules/whmcs-connector/),
        // not branding_saas.json.
        $whmcsUrl = trim((string) ($state['whmcs_url'] ?? ''));
        Setting::set(ApplyWhmcsConnectorToWebsites::SETTING_KEY, $whmcsUrl);
        $whmcsApplied = false;
        if ($whmcsUrl !== '') {
            ApplyWhmcsConnectorToWebsites::dispatch();
            $whmcsApplied = true;
        }

        Notification::make()
            ->title('Branding saved')
            ->body('Apply job queued — branding_saas.json will be symlinked into every install'.($whmcsApplied ? ' AND the WHMCS connector settings.json will be written' : '').' on the next worker cycle. Watch under Microweber → Queue Jobs.')
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Save + apply to all installs')
                ->color('primary')
                ->icon('heroicon-o-check')
                ->action('save'),
            Action::make('apply')
                ->label('Re-apply to all installs (without editing)')
                ->color('gray')
                ->icon('heroicon-o-arrow-path')
                ->requiresConfirmation()
                ->modalDescription('Dispatches the apply job without re-writing the JSON. Useful after a fresh install needs the branding push.')
                ->action(function () {
                    ApplyWhitelabelToWebsites::dispatch();
                    Notification::make()
                        ->title('Apply job queued')
                        ->success()
                        ->send();
                }),
        ];
    }

    // ----------------------------------------------------------------
    // File path / read / write helpers (public so tests + the apply
    // job can re-use them without duplicating the logic)
    // ----------------------------------------------------------------

    public static function brandingPath(): string
    {
        // config()'s default arg only fires when the key is MISSING,
        // not when it's present-but-null. Coerce empty/null to the
        // production default so a wiped config entry can't produce
        // `/storage/branding_saas.json` (which would silently write
        // to the filesystem root).
        $shared = (string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest');
        if ($shared === '') {
            $shared = '/usr/share/microweber/latest';
        }

        return rtrim($shared, '/').'/storage/branding_saas.json';
    }

    public static function readBrandingJson(): string
    {
        $path = self::brandingPath();
        $contents = @file_get_contents($path);

        return $contents === false ? '{}' : $contents;
    }

    /**
     * Decode JSON or return null. Caller must check for null +
     * `json_last_error_msg()` to surface the parse error to the
     * operator (we don't throw here because Filament Notifications
     * are how we report user-facing errors on this page).
     *
     * @return array<string, mixed>|null
     */
    public static function tryDecode(string $raw): ?array
    {
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return null;
        }

        return $decoded;
    }

    /**
     * Write atomically: tmp file in same dir → rename. rename(2) is
     * atomic on the same filesystem so the running sites never see
     * a half-written file. Caller has already validated JSON parses.
     */
    public static function writeBrandingJsonAtomic(string $contents): void
    {
        $path = self::brandingPath();
        $dir = dirname($path);
        if (! is_dir($dir)) {
            if (! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                throw new \RuntimeException("Could not create dir: {$dir}");
            }
        }
        $tmp = $path.'.tmp.'.bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $contents) === false) {
            throw new \RuntimeException("Failed to write {$tmp}");
        }
        if (@rename($tmp, $path)) {
            return;
        }
        $remove = Process::run(['rm', '-f', $path]);
        if (! $remove->successful()) {
            @unlink($tmp);
            throw new \RuntimeException("Failed to rename {$tmp} → {$path}");
        }
        if (! @rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Failed to rename {$tmp} → {$path} after removing the broken target");
        }
    }
}

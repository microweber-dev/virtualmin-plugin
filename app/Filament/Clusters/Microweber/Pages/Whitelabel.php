<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Jobs\ApplyWhitelabelToWebsites;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * Microweber → Whitelabel — operator-facing editor for the
 * shared `branding_saas.json` that drives every install's
 * brand name, favicon, logos, support links and marketplace
 * config.
 *
 * Why JSON-as-textarea instead of structured fields: Microweber's
 * branding schema is upstream and mutates between MW core
 * versions. A free-form JSON textarea stays compatible across
 * upgrades; if the operator needs structured editing they can
 * round-trip through any JSON editor of their choice. We
 * validate the JSON parses on save so a typo can't ship to all
 * sites.
 *
 * Storage: written to `<shared>/storage/branding_saas.json`
 * (default `/usr/share/microweber/latest/storage/branding_saas.json`).
 * The vendor `MicroweberWhitelabelWebsiteApply::apply()` then
 * symlinks that file into every per-install storage dir, so the
 * write is the source of truth and `apply` is the cheap fan-out.
 *
 * On Save:
 *   1. Validate JSON parses
 *   2. Atomic write (tmp + rename) so a crashed FPM doesn't leave
 *      a half-written file the running sites would choke on
 *   3. Dispatch ApplyWhitelabelToWebsites — operator sees a
 *      Notification with the install count and can watch progress
 *      under Microweber → Queue Jobs.
 */
class Whitelabel extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-paint-brush';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Whitelabel';

    protected static ?string $title = 'Whitelabel branding';

    protected static ?int $navigationSort = 50;

    protected string $view = 'filament.clusters.microweber.pages.whitelabel';

    public ?array $data = [];

    public function mount(): void
    {
        $this->form->fill([
            'branding_json' => self::readBrandingJson(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Textarea::make('branding_json')
                    ->label('branding_saas.json')
                    ->rows(20)
                    ->autosize(false)
                    ->extraInputAttributes(['style' => 'font-family: monospace;'])
                    ->helperText('Free-form JSON. Common keys: brand_name, favicon (URL), logo (URL), support_url, marketplace_url. Saved to ' . self::brandingPath() . ' and symlinked into every install on save.'),
            ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $raw   = trim((string) ($state['branding_json'] ?? ''));

        if ($raw === '') {
            $raw = '{}';
        }

        // Validate JSON parses — refuse to write garbage that would
        // brick every install's branding load.
        $decoded = json_decode($raw, true);
        if ($decoded === null && json_last_error() !== JSON_ERROR_NONE) {
            Notification::make()
                ->title('Invalid JSON')
                ->body('Save aborted: ' . json_last_error_msg())
                ->danger()
                ->send();
            return;
        }

        try {
            self::writeBrandingJsonAtomic($raw);
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Failed to write branding_saas.json')
                ->body($e->getMessage())
                ->danger()
                ->send();
            return;
        }

        ApplyWhitelabelToWebsites::dispatch();

        Notification::make()
            ->title('Branding saved')
            ->body('Apply job queued — branding_saas.json will be symlinked into every install on the next worker cycle. Watch under Microweber → Queue Jobs.')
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

    /** Resolve the on-disk path for the shared branding JSON. */
    public static function brandingPath(): string
    {
        $shared = (string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest');
        return rtrim($shared, '/') . '/storage/branding_saas.json';
    }

    /** Best-effort read; returns '{}' if the file doesn't exist yet. */
    public static function readBrandingJson(): string
    {
        $path = self::brandingPath();
        if (!is_file($path)) {
            return '{}';
        }
        $contents = @file_get_contents($path);
        return $contents === false ? '{}' : $contents;
    }

    /**
     * Write atomically: tmp file in same dir → rename. rename(2) is
     * atomic on the same filesystem so the running sites never see
     * a half-written file. Caller has already validated JSON parses.
     */
    public static function writeBrandingJsonAtomic(string $contents): void
    {
        $path = self::brandingPath();
        $dir  = dirname($path);
        if (!is_dir($dir)) {
            if (!@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new \RuntimeException("Could not create dir: {$dir}");
            }
        }
        $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, $contents) === false) {
            throw new \RuntimeException("Failed to write {$tmp}");
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException("Failed to rename {$tmp} → {$path}");
        }
    }
}

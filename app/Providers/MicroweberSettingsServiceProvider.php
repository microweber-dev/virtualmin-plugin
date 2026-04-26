<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Setting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Reads the `microweber_settings` table at boot and merges any
 * recognised keys into `config('virtualmin.*')` so existing
 * `config()` consumers transparently see DB-backed overrides.
 *
 * Why this exists: rather than refactoring every consumer to read
 * from `Setting::get(…)` directly, we let the Filament Settings
 * page write to one place (the table) and let the rest of the
 * codebase keep using `config('virtualmin.default_install_type')`
 * etc. — the override happens once at boot.
 *
 * Failure mode: if the table doesn't exist yet (fresh install
 * before migrations have been run) or the DB is offline, we log
 * a warning and skip — the app still boots with the env-file
 * defaults baked into config/virtualmin.php.
 *
 * Each entry maps `microweber_settings.key` → `config()` path.
 * Add new operator-tunable defaults here as they're surfaced on
 * the Settings page.
 */
class MicroweberSettingsServiceProvider extends ServiceProvider
{
    /**
     * @var array<string, string>  setting-key → dotted config path
     */
    protected const OVERRIDES = [
        'default_install_type' => 'virtualmin.default_install_type',
        'default_db_driver'    => 'virtualmin.default_db_driver',
        'default_language'     => 'virtualmin.default_language',
    ];

    public function boot(): void
    {
        try {
            $rows = Setting::all();
        } catch (QueryException $e) {
            // Common pre-migration case: "no such table: microweber_settings".
            // Don't blow up the boot; the env-file defaults stay in effect.
            Log::warning('Microweber settings overrides skipped: ' . $e->getMessage());
            return;
        } catch (Throwable $e) {
            Log::warning('Microweber settings overrides skipped: ' . $e->getMessage());
            return;
        }

        foreach (self::OVERRIDES as $settingKey => $configPath) {
            if (!array_key_exists($settingKey, $rows)) {
                continue;
            }
            $value = $rows[$settingKey];
            if ($value === null || $value === '') {
                continue;
            }
            config([$configPath => $value]);
        }
    }
}

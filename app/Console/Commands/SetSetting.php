<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Setting;
use Illuminate\Console\Command;

/**
 * Quick CLI for the `microweber_settings` key/value table.
 *
 * The Filament Settings/Whitelabel/EnvVars pages already write
 * to this table, but ops sometimes want to set a single key from
 * a deploy script without spinning up Tinker. Two modes:
 *
 *   php artisan microweber:set-setting <key>            # show current value
 *   php artisan microweber:set-setting <key> <value>    # write
 *   php artisan microweber:set-setting <key> --delete   # remove the row
 *
 * Reads/writes go through `App\Models\Setting`, which is the
 * same path the `MicroweberSettingsServiceProvider` reads at
 * boot to merge into config.
 */
class SetSetting extends Command
{
    protected $signature = 'microweber:set-setting
                            {key       : Setting key (e.g. default_install_type, microweber.env_vars)}
                            {value?    : Value to write. Omit to read; use --delete to remove.}
                            {--delete  : Remove the setting row entirely}';

    protected $description = 'Read / write / delete a row in the microweber_settings table';

    public function handle(): int
    {
        $key    = (string) $this->argument('key');
        $value  = $this->argument('value');
        $delete = (bool) $this->option('delete');

        if ($delete) {
            $deleted = Setting::query()->where('key', $key)->delete();
            $this->info("Deleted {$deleted} row(s) for key '{$key}'.");
            return self::SUCCESS;
        }

        if ($value === null) {
            $current = Setting::get($key);
            if ($current === null) {
                $this->warn("Setting '{$key}' is not set.");
            } else {
                $this->line($current);
            }
            return self::SUCCESS;
        }

        Setting::set($key, (string) $value);
        $this->info("Set '{$key}' = '{$value}'.");

        return self::SUCCESS;
    }
}

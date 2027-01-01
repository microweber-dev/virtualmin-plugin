<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\ApplyEnvVarsToWebsites;
use App\Models\Setting;
use Illuminate\Console\Command;

/**
 * CLI entry point for the same fan-out the Microweber → Global
 * Env Vars Filament page dispatches on save.
 *
 * Reads the cluster-wide env vars from
 * `Setting::get('microweber.env_vars')` and rewrites the
 * `### MW_ENV_VARS_APPLY ###` block in every install's `.env`
 * via the vendor `MicroweberEnvFileWebsiteApply`.
 *
 * Two modes (mirroring `microweber:run-command`):
 *
 *   php artisan microweber:apply-env-vars              # inline
 *   php artisan microweber:apply-env-vars --queue=true # async
 *
 * Inline is the default so a deploy/cron job gets a synchronous
 * exit code.
 *
 * If the Setting row is absent or empty, the command prints a
 * warning and returns SUCCESS (no-op, not an error — ops asked
 * for an apply, the answer was "nothing to apply").
 */
class ApplyEnvVars extends Command
{
    protected $signature = 'microweber:apply-env-vars
                            {--queue=false : Dispatch to the queue instead of running inline}
                            {--path= : Apply to a single install path (its .env) instead of every registered install}';

    protected $description = 'Apply the cluster-wide env vars (Setting microweber.env_vars) to every install';

    public function handle(): int
    {
        $queue = filter_var($this->option('queue'), FILTER_VALIDATE_BOOLEAN);

        // Single-install mode: apply directly to one .env by path. Used by the
        // site installer at creation time so a freshly-provisioned site gets the
        // operator's env vars (AI provider, image provider, etc.) immediately,
        // without waiting to be registered + swept by the all-installs fan-out.
        $path = trim((string) $this->option('path'));
        if ($path !== '') {
            if (! is_dir($path)) {
                $this->error("Install path not found: {$path}");

                return self::FAILURE;
            }

            $vars = ApplyEnvVarsToWebsites::parseTextarea(Setting::get('microweber.env_vars', '') ?? '');
            if ($vars === []) {
                $this->warn('Setting `microweber.env_vars` is empty — nothing to apply.');

                return self::SUCCESS;
            }

            $apply = new \MicroweberPackages\SharedServerScripts\MicroweberEnvFileWebsiteApply;
            $apply->setWebPath($path);
            $apply->applyEnvVars($vars);
            $this->info('Applied '.count($vars)." env vars to {$path}/.env");

            return self::SUCCESS;
        }

        $textarea = Setting::get('microweber.env_vars', '') ?? '';
        if (trim($textarea) === '') {
            $this->warn('Setting `microweber.env_vars` is empty — nothing to apply.');
            $this->line('Set vars via Microweber → Global Env Vars in the dashboard, or:');
            $this->line('  php artisan tinker --execute="App\\Models\\Setting::set(\'microweber.env_vars\', \"FOO=bar\")"');

            return self::SUCCESS;
        }

        if ($queue) {
            ApplyEnvVarsToWebsites::dispatch();
            $this->info('Dispatched ApplyEnvVarsToWebsites to the queue.');

            return self::SUCCESS;
        }

        $this->info('Applying env vars to every Microweber install (inline)…');
        (new ApplyEnvVarsToWebsites)->handle();
        $this->info('Done. Per-install outcomes + applied/skipped/failed totals are in the Laravel log.');

        return self::SUCCESS;
    }
}

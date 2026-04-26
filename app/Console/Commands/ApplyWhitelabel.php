<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\ApplyWhitelabelToWebsites;
use Illuminate\Console\Command;

/**
 * CLI entry point for the same fan-out the Microweber → Whitelabel
 * Filament page dispatches on save.
 *
 * The vendor `MicroweberWhitelabelWebsiteApply::apply()` only
 * symlinks `<shared>/storage/branding_saas.json` into every
 * install's storage dir. The Filament page edits the JSON; this
 * command lets ops re-run the symlink fan-out from cron / a CI
 * step / a deployment hook without going through the UI.
 *
 * Two modes (mirroring `microweber:run-command`):
 *
 *   php artisan microweber:apply-whitelabel              # inline
 *   php artisan microweber:apply-whitelabel --queue=true # async
 *
 * Inline is the default so a deploy script gets a synchronous
 * exit code. --queue=true is for ops who want the apply to run on
 * the supervisor queue worker instead of blocking the shell.
 *
 * Exit code: SUCCESS even if individual installs fail (the job
 * log-and-swallows per-install exceptions so one bad install
 * can't block the rest); SUCCESS for the queued path is "queued
 * cleanly", not "applied successfully".
 */
class ApplyWhitelabel extends Command
{
    protected $signature = 'microweber:apply-whitelabel
                            {--queue=false : Dispatch to the queue instead of running inline}';

    protected $description = 'Re-symlink branding_saas.json into every Microweber install';

    public function handle(): int
    {
        $queue = filter_var($this->option('queue'), FILTER_VALIDATE_BOOLEAN);

        if ($queue) {
            ApplyWhitelabelToWebsites::dispatch();
            $this->info('Dispatched ApplyWhitelabelToWebsites to the queue.');
            return self::SUCCESS;
        }

        $this->info('Applying whitelabel to every Microweber install (inline)…');
        (new ApplyWhitelabelToWebsites())->handle();
        $this->info('Done. Per-install outcomes + applied/skipped/failed totals are in the Laravel log.');

        return self::SUCCESS;
    }
}

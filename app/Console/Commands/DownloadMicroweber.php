<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\DownloadMicroweber as DownloadMicroweberJob;
use Illuminate\Console\Command;

/**
 * CLI entry point for downloading the shared Microweber core, modules
 * and templates into /usr/share/microweber/latest (or wherever
 * virtualmin.shared_mw_path points).
 *
 * Ported from the old Modules\Microweber\App\Console\Commands\
 * DownloadMicroweber, with three changes worth calling out:
 *
 * - Namespace moves into the new App\Console\Commands tree so Laravel's
 *   built-in command discovery picks it up without a custom
 *   ConsoleKernel::commands() registration.
 * - --queue flag (default true): the download is long-running, so on a
 *   production host running `php artisan microweber:download` dispatches
 *   onto the Supervisor-managed queue worker and returns immediately.
 *   On a fresh install or during debugging `--queue=false` runs the job
 *   synchronously so stdout shows progress.
 * - Targets App\Jobs\DownloadMicroweber (the Virtualmin-era port),
 *   not the PhyrePanel Modules\Microweber\Jobs\DownloadMicroweber.
 */
class DownloadMicroweber extends Command
{
    protected $signature = 'microweber:download
                            {--queue=true : Dispatch to the queue instead of running inline}';

    protected $description = 'Download the shared Microweber core, modules and templates';

    public function handle(): int
    {
        $queue = filter_var($this->option('queue'), FILTER_VALIDATE_BOOLEAN);

        if ($queue) {
            DownloadMicroweberJob::dispatch();
            $this->info('microweber:download dispatched to queue');
            return self::SUCCESS;
        }

        $this->info('Running microweber:download inline (this may take several minutes)');
        (new DownloadMicroweberJob())->handle();
        $this->info('microweber:download finished');

        return self::SUCCESS;
    }
}

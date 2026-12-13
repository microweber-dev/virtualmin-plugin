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
                            {--queue=true : Dispatch to the queue instead of running inline}
                            {--branch= : Git branch to download the core from (e.g. filament-5) instead of the stable/dev channel}
                            {--channel= : Release channel: stable|dev, OR a branch name (anything else is treated as --branch)}
                            {--repo= : Git remote to clone the branch from (defaults to config virtualmin.mw_git_repo)}';

    protected $description = 'Download the shared Microweber core, modules and templates (stable/dev channel, or a git --branch)';

    public function handle(): int
    {
        $queue = filter_var($this->option('queue'), FILTER_VALIDATE_BOOLEAN);

        [$releaseSource, $branch] = $this->resolveSourceAndBranch();
        $repo = (string) ($this->option('repo') ?? '') ?: null;

        if ($queue) {
            DownloadMicroweberJob::dispatch($releaseSource, $branch, $repo);
            $this->info($branch !== null
                ? "microweber:download dispatched to queue (branch={$branch})"
                : 'microweber:download dispatched to queue');

            return self::SUCCESS;
        }

        $this->info('Running microweber:download inline (this may take several minutes)');
        (new DownloadMicroweberJob($releaseSource, $branch, $repo))->handle();
        $this->info('microweber:download finished');

        return self::SUCCESS;
    }

    /**
     * Fold --branch / --channel into (releaseSource, branch). An explicit
     * --branch wins. Otherwise --channel is either a known channel
     * (stable|dev → releaseSource) or, for any other value, a branch name
     * (so `--channel=filament-5` works as the operator expects). Nothing
     * passed → (null, null) = fall back to the persisted Setting/config.
     *
     * @return array{0: ?string, 1: ?string}  [releaseSource, branch]
     */
    protected function resolveSourceAndBranch(): array
    {
        $branchOpt = trim((string) ($this->option('branch') ?? ''));
        if ($branchOpt !== '') {
            return [null, $branchOpt];
        }

        $channel = trim((string) ($this->option('channel') ?? ''));
        if ($channel === '') {
            return [null, null];
        }
        if (in_array($channel, [DownloadMicroweberJob::RELEASE_STABLE, DownloadMicroweberJob::RELEASE_DEV], true)) {
            return [$channel, null];
        }

        // Any other channel string is a branch name.
        return [null, $channel];
    }
}

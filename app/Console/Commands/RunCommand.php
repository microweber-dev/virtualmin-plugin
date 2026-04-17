<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RunInstallationCommands;
use Illuminate\Console\Command;

/**
 * CLI entry point for dispatching an artisan/composer command against
 * one (or every) Microweber installation on this host.
 *
 * Thin wrapper around App\Jobs\RunInstallationCommands — ported from
 * Modules\Microweber\App\Console\Commands\RunInstallationCommand. Two
 * practical changes over the old one:
 *
 * - Targets the new App\Jobs namespace (the Virtualmin port).
 * - Adds --queue (default false): the old command ran the job inline
 *   because PhyrePanel didn't always have a reliable queue worker.
 *   On this Virtualmin deployment the Supervisor-managed
 *   mw-queue-worker pool is always running, so operators running a
 *   fleet-wide bulk command can dispatch async with --queue=true;
 *   inline remains the default so `php artisan microweber:run-command`
 *   keeps its existing semantics for anyone scripting against it.
 *
 * Exit code mirrors the job's outcome: jobs that log errors still
 * return SUCCESS (by design — we want the bulk loop to continue), but
 * the inline path propagates an unrecoverable exception through
 * Laravel's command error handler for the caller to see.
 */
class RunCommand extends Command
{
    protected $signature = 'microweber:run-command
                            {command : The artisan or composer command to run (e.g. cache:clear, composer:dump)}
                            {--installation-id= : Only run for this MicroweberInstallation id}
                            {--queue=false : Dispatch to the queue instead of running inline}';

    protected $description = 'Run an artisan or composer command across Microweber installations';

    public function handle(): int
    {
        $command        = (string) $this->argument('command');
        $installationId = $this->option('installation-id');
        $installationId = $installationId !== null ? (int) $installationId : null;
        $queue          = filter_var($this->option('queue'), FILTER_VALIDATE_BOOLEAN);

        $target = $installationId !== null
            ? "installation #{$installationId}"
            : 'all installations';

        if ($queue) {
            RunInstallationCommands::dispatch($command, $installationId);
            $this->info("Dispatched '{$command}' to queue for {$target}");
            return self::SUCCESS;
        }

        $this->info("Running '{$command}' inline for {$target}");
        (new RunInstallationCommands($command, $installationId))->handle();
        $this->info('Done. Per-installation outcomes are in the Laravel log.');

        return self::SUCCESS;
    }
}

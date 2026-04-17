<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\RunInstallationCommands;
use Illuminate\Console\Command;

/**
 * Convenience wrapper around microweber:run-command pinned to the
 * `microweber:vendor-assets-symlink` operation — the one bulk task
 * operators run often enough to deserve its own short name.
 *
 * Ported from Modules\Microweber\App\Console\Commands\
 * RunVendorAssetsSymlink. Delegates to the new App\Jobs\
 * RunInstallationCommands (the Virtualmin port) and picks up the
 * same --queue flag as microweber:run-command so async dispatch
 * is one option away when fanning out across a large fleet.
 */
class RunVendorAssetsSymlink extends Command
{
    /**
     * The artisan command this job pins to. Kept as a constant so the
     * signature, description and handler stay in lockstep when the
     * downstream name changes.
     */
    protected const TARGET_COMMAND = 'microweber:vendor-assets-symlink';

    protected $signature = 'microweber:run-vendor-assets-symlink
                            {--installation-id= : Only run for this MicroweberInstallation id}
                            {--queue=false : Dispatch to the queue instead of running inline}';

    protected $description = 'Run microweber:vendor-assets-symlink across Microweber installations';

    public function handle(): int
    {
        $installationId = $this->option('installation-id');
        $installationId = $installationId !== null ? (int) $installationId : null;
        $queue          = filter_var($this->option('queue'), FILTER_VALIDATE_BOOLEAN);

        $target = $installationId !== null
            ? "installation #{$installationId}"
            : 'all installations';

        if ($queue) {
            RunInstallationCommands::dispatch(self::TARGET_COMMAND, $installationId);
            $this->info("Dispatched '" . self::TARGET_COMMAND . "' to queue for {$target}");
            return self::SUCCESS;
        }

        $this->info("Running '" . self::TARGET_COMMAND . "' inline for {$target}");
        (new RunInstallationCommands(self::TARGET_COMMAND, $installationId))->handle();
        $this->info('Done. Per-installation outcomes are in the Laravel log.');

        return self::SUCCESS;
    }
}

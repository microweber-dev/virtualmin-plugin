<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\MicroweberInstallation;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Queue job that runs a single artisan/composer command against one or
 * every MicroweberInstallation.
 *
 * Ported from PhyrePanel's `Modules\Microweber\Jobs\RunInstallationCommands`
 * with two required changes:
 *
 * - The old job went through `App\ShellApi` for all shell-outs, which
 *   was a thin exec() wrapper bound to PhyrePanel's panel-specific
 *   command pipeline. We now use Laravel's `Process` facade so stdout,
 *   stderr and exit codes arrive as typed values we can assert on.
 * - The old job derived the unix user by chaining
 *   `$installation->domain->hosting_subscription->system_username`
 *   through three PhyrePanel tables. Under Virtualmin the username
 *   now lives on the installation row directly (`system_username`),
 *   so the whole chain collapses into a single accessor call and
 *   this job no longer touches any PhyrePanel models.
 */
class RunInstallationCommands implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /**
     * Seconds any per-command Process call is allowed to run. Composer
     * dumps on a slow disk routinely take a minute or two, so we give
     * the whole job plenty of headroom and let the queue worker's own
     * timeout be the backstop for runaway invocations.
     */
    public int $timeout = 600;

    public function __construct(
        protected string $command,
        protected ?int $installationId = null,
    ) {
    }

    public function handle(): void
    {
        $query = MicroweberInstallation::query();

        if ($this->installationId !== null) {
            $query->whereKey($this->installationId);
        }

        $installations = $query->get();

        if ($installations->isEmpty()) {
            Log::info("RunInstallationCommands: no installations matched for '{$this->command}'");
            return;
        }

        foreach ($installations as $installation) {
            try {
                $this->runForInstallation($installation);
            } catch (Throwable $e) {
                Log::error(
                    "RunInstallationCommands: '{$this->command}' failed for "
                    . "{$installation->domain_name}: {$e->getMessage()}"
                );
            }
        }
    }

    protected function runForInstallation(MicroweberInstallation $installation): void
    {
        $username     = $installation->system_username;
        $installPath  = $installation->installation_path;

        if ($username === null || $username === '') {
            Log::warning("Skipping {$installation->domain_name}: no system_username on record");
            return;
        }

        if (!is_dir($installPath)) {
            Log::warning("Skipping {$installation->domain_name}: install path missing {$installPath}");
            return;
        }

        match ($this->command) {
            'cache:clear',
            'microweber:vendor-assets-symlink',
            'microweber:reload-database' =>
                $this->runArtisanCommand($installPath, $this->command, $username),

            'composer:dump'            => $this->runComposerCommand($installPath, 'dump-autoload', $username),
            'composer:publish-assets'  => $this->runComposerCommand($installPath, 'publish-assets', $username),

            default => $this->runArtisanCommand($installPath, $this->command, $username),
        };

        Log::info("RunInstallationCommands: '{$this->command}' succeeded for {$installation->domain_name}");
    }

    protected function runArtisanCommand(string $installPath, string $command, string $username): void
    {
        $artisan = $installPath . '/artisan';
        if (!is_file($artisan)) {
            throw new \RuntimeException("artisan not found at {$artisan}");
        }

        // `sudo -u <user>` ensures created files are owned by the domain
        // user, not by the root process that dispatched the queue job.
        $result = Process::path($installPath)
            ->timeout(300)
            ->run(['sudo', '-u', $username, '-H', 'php', $artisan, ...$this->splitArgs($command)]);

        $this->fixOwnershipAndPermissions($installPath, $username);

        if ($result->failed()) {
            throw new \RuntimeException(
                "artisan {$command} failed (exit {$result->exitCode()}): {$result->errorOutput()}"
            );
        }
    }

    protected function runComposerCommand(string $installPath, string $command, string $username): void
    {
        if (!is_file($installPath . '/composer.json')) {
            throw new \RuntimeException("composer.json missing under {$installPath}");
        }

        $result = Process::path($installPath)
            ->timeout(600)
            ->run(['sudo', '-u', $username, '-H', 'composer', ...$this->splitArgs($command)]);

        $this->fixOwnershipAndPermissions($installPath, $username);

        if ($result->failed()) {
            throw new \RuntimeException(
                "composer {$command} failed (exit {$result->exitCode()}): {$result->errorOutput()}"
            );
        }
    }

    protected function fixOwnershipAndPermissions(string $installPath, string $username): void
    {
        Process::timeout(120)->run(['chown', '-R', "{$username}:{$username}", $installPath]);

        foreach ([$installPath . '/storage', $installPath . '/public/storage'] as $storage) {
            if (is_dir($storage)) {
                Process::timeout(60)->run(['chmod', '-R', '775', $storage]);
            }
        }
    }

    /**
     * Split a user-provided command string into argv parts so the
     * Process array form stays tamper-proof. We still only accept
     * space-separated tokens; shell quoting and glob expansion are
     * deliberately unsupported — callers that need those should build
     * argv themselves and ship a dedicated job.
     *
     * @return array<int, string>
     */
    protected function splitArgs(string $command): array
    {
        return preg_split('/\s+/', trim($command)) ?: [];
    }
}

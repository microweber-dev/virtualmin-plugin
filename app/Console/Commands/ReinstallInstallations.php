<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\MicroweberInstallation;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use MicroweberPackages\SharedServerScripts\MicroweberReinstaller;
use MicroweberPackages\SharedServerScripts\MicroweberWhitelabelWebsiteApply;
use Throwable;

/**
 * Re-runs the shared-server-scripts MicroweberReinstaller against every
 * (or one selected) MicroweberInstallation row so an out-of-sync
 * per-domain tree gets refreshed from /usr/share/microweber/latest.
 *
 * Ported from Modules\Microweber\App\Console\Commands\
 * ReinstallMicroweberInstallations with the PhyrePanel-isms stripped:
 *
 * - The old version chained installation → domain → hosting_subscription
 *   to retrieve the unix user. Virtualmin puts system_username on the
 *   installation row directly, so the lookup collapses to a property
 *   read — and this command no longer touches any PhyrePanel model.
 * - The chmod +x call against the shared-server-scripts shell-scripts
 *   dir used to be a plain shell_exec on a hard-coded
 *   /usr/local/phyre/... path; it's replaced with Process::run and
 *   base_path() so the command works wherever the dashboard is
 *   deployed.
 * - Installation type honours the record's `installation_type`
 *   (symlink vs standalone) rather than hard-coding symlink.
 * - --installation= lets an operator repair a single domain without
 *   fanning the reinstaller across the whole fleet; useful when
 *   triaging a drift report from the Filament Domains page.
 * - Whitelabel reapplies inline so this one command brings the
 *   install back to parity without needing the whitelabel job queued
 *   separately.
 */
class ReinstallInstallations extends Command
{
    protected $signature = 'microweber:reinstall-installations
                            {--installation= : Only reinstall this MicroweberInstallation id}
                            {--skip-whitelabel : Skip the whitelabel apply step}';

    protected $description = 'Refresh per-domain Microweber trees from the shared source tree';

    public function handle(): int
    {
        $this->chmodShellScripts();

        $query = MicroweberInstallation::query();

        $installationId = $this->option('installation');
        if ($installationId !== null) {
            $query->whereKey($installationId);
        }

        $installations = $query->get();

        if ($installations->isEmpty()) {
            $this->warn('No MicroweberInstallation rows matched.');
            return self::SUCCESS;
        }

        $sharedApp = (string) (config('microweber.sharedPaths.app')
            ?? config('virtualmin.shared_mw_path', '/usr/share/microweber/latest'));

        $skipWhitelabel = (bool) $this->option('skip-whitelabel');

        $failures = 0;
        foreach ($installations as $installation) {
            $domain = $installation->domain_name ?? ('installation #' . $installation->id);

            if (!is_dir($installation->installation_path)) {
                $this->warn("Skipping {$domain}: install path missing ({$installation->installation_path})");
                continue;
            }

            $this->info("Repairing {$domain}");

            try {
                $this->runReinstaller($installation, $sharedApp);

                if (!$skipWhitelabel) {
                    $this->applyWhitelabel($installation, $sharedApp);
                }
            } catch (Throwable $e) {
                $failures++;
                $this->error("  {$domain}: " . $e->getMessage());
            }
        }

        if ($failures > 0) {
            $this->error("{$failures} installation(s) failed — see log for details");
            return self::FAILURE;
        }

        $this->info('All installations repaired.');
        return self::SUCCESS;
    }

    /**
     * Ensure the shared-server-scripts shell helpers are executable.
     * Runs as-is on any deploy path because we resolve through
     * base_path(), unlike the old hard-coded /usr/local/phyre/... path.
     */
    protected function chmodShellScripts(): void
    {
        $scriptsDir = base_path('vendor/microweber-packages/shared-server-scripts/shell-scripts');

        if (!is_dir($scriptsDir)) {
            return;
        }

        $scripts = glob($scriptsDir . '/*.sh') ?: [];
        if ($scripts === []) {
            return;
        }

        Process::timeout(30)->run(['chmod', '+x', ...$scripts]);
    }

    protected function runReinstaller(MicroweberInstallation $installation, string $sharedApp): void
    {
        $reinstaller = new MicroweberReinstaller();

        if ($installation->installation_type === MicroweberInstallation::TYPE_STANDALONE) {
            $reinstaller->setStandaloneInstallation();
        } else {
            $reinstaller->setSymlinkInstallation();
        }

        $username = $installation->system_username;
        if ($username !== null && $username !== '') {
            $reinstaller->setChownUser($username);
        }

        $reinstaller->setPath($installation->installation_path);
        $reinstaller->setSourcePath($sharedApp);

        $status = $reinstaller->run();

        if (is_array($status) && ($status['success'] ?? false) === false) {
            throw new \RuntimeException($status['message'] ?? 'reinstaller returned failure status');
        }
    }

    protected function applyWhitelabel(MicroweberInstallation $installation, string $sharedApp): void
    {
        try {
            $apply = new MicroweberWhitelabelWebsiteApply();
            $apply->setWebPath($installation->installation_path);
            $apply->setSharedPath($sharedApp);
            $apply->apply();
        } catch (Throwable $e) {
            // Non-fatal: the reinstall itself succeeded. Surface the
            // warning through the CLI output but keep going.
            $this->warn('  whitelabel apply failed: ' . $e->getMessage());
        }
    }
}

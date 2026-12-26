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
use MicroweberPackages\SharedServerScripts\MicroweberWhitelabelWebsiteApply;
use Throwable;

/**
 * Walks every MicroweberInstallation row and runs the
 * vendor MicroweberWhitelabelWebsiteApply against each install
 * path so the shared `branding_saas.json` becomes visible inside
 * every per-domain install.
 *
 * The vendor
 * applier just symlinks `<shared>/storage/branding_saas.json` into
 * `<install>/storage/branding_saas.json` — so the JSON is the
 * source of truth, and "applying" is the cheap step. The Filament
 * Whitelabel page writes the JSON, then dispatches this job to
 * fan it out.
 *
 * Per-install failures are logged and swallowed: one broken
 * install must not block the rest of the cluster from getting
 * the new brand.
 */
class ApplyWhitelabelToWebsites implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function handle(): void
    {
        $sharedPath = (string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest');

        $installs = MicroweberInstallation::query()
            ->whereNotNull('installation_path')
            ->get();

        $applied = 0;
        $skipped = 0;
        $failed = 0;

        $sharedReal = realpath($sharedPath) ?: rtrim($sharedPath, '/');

        foreach ($installs as $install) {
            $installPath = (string) $install->installation_path;
            if (! is_dir($installPath)) {
                Log::warning("ApplyWhitelabelToWebsites: skipping {$install->domain_name} — install path missing: {$installPath}");
                $skipped++;

                continue;
            }

            // Never apply to the shared tree itself: the applier symlinks
            // <shared>/storage/branding_saas.json into <install>/storage/,
            // so webPath == sharedPath would point the source file at
            // itself (a self-referential symlink). That dangling loop is
            // silently tolerated without open_basedir but raises an
            // is_file() warning under it, 500-ing every site that symlinks
            // to the shared source. Guard it out.
            $installReal = realpath($installPath) ?: rtrim($installPath, '/');
            if ($installReal === $sharedReal) {
                Log::warning("ApplyWhitelabelToWebsites: skipping {$install->domain_name} — install path is the shared tree ({$installPath}); would self-link the branding source");
                $skipped++;

                continue;
            }

            try {
                $apply = $this->makeApplier();
                $apply->setWebPath($installPath);
                $apply->setSharedPath($sharedPath);
                $apply->apply();
                $applied++;
            } catch (Throwable $e) {
                Log::warning("ApplyWhitelabelToWebsites: {$install->domain_name} failed: ".$e->getMessage());
                $failed++;
            }
        }

        Log::info("ApplyWhitelabelToWebsites: applied={$applied} skipped={$skipped} failed={$failed} (total={$installs->count()})");
    }

    /**
     * Factory seam — subclass and override in tests to inject
     * a Mockery double instead of touching the real file system.
     */
    protected function makeApplier(): MicroweberWhitelabelWebsiteApply
    {
        return new MicroweberWhitelabelWebsiteApply;
    }
}

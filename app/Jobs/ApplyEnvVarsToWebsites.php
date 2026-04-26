<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\MicroweberInstallation;
use App\Models\Setting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use MicroweberPackages\SharedServerScripts\MicroweberEnvFileWebsiteApply;
use Throwable;

/**
 * Walks every MicroweberInstallation and applies the operator's
 * global env vars (stored in `Setting::get('microweber.env_vars')`)
 * into each install's `.env` file via the vendor
 * `MicroweberEnvFileWebsiteApply`.
 *
 * Ported from PhyrePanel's `UpdateEnvVarsToWebsites`. The vendor
 * applier wraps the operator's vars in the `### MW_ENV_VARS_APPLY ###`
 * / `### END_MW_ENV_VARS_APPLY ###` markers so subsequent applies
 * just rewrite that block without disturbing the rest of the file.
 *
 * Per-install failures are logged-and-swallowed so one broken
 * install can't block the rest of the cluster from getting
 * the new vars.
 */
class ApplyEnvVarsToWebsites implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries   = 1;
    public int $timeout = 600;

    public function handle(): void
    {
        $envVars = self::parseTextarea(Setting::get('microweber.env_vars', '') ?? '');

        if ($envVars === []) {
            Log::info('ApplyEnvVarsToWebsites: no env vars set; nothing to apply');
            return;
        }

        $installs = MicroweberInstallation::query()
            ->whereNotNull('installation_path')
            ->get();

        $applied = 0;
        $skipped = 0;
        $failed  = 0;

        foreach ($installs as $install) {
            $installPath = (string) $install->installation_path;
            if (!is_dir($installPath)) {
                Log::warning("ApplyEnvVarsToWebsites: skipping {$install->domain_name} — install path missing: {$installPath}");
                $skipped++;
                continue;
            }

            try {
                $apply = $this->makeApplier();
                $apply->setWebPath($installPath);
                $apply->applyEnvVars($envVars);
                $applied++;
            } catch (Throwable $e) {
                Log::warning("ApplyEnvVarsToWebsites: {$install->domain_name} failed: " . $e->getMessage());
                $failed++;
            }
        }

        Log::info("ApplyEnvVarsToWebsites: applied={$applied} skipped={$skipped} failed={$failed} (total={$installs->count()})");
    }

    /**
     * Parse the operator's textarea into an associative array.
     * One KEY=VALUE pair per line. Lines without `=` and lines
     * starting with `#` (comments) are skipped silently.
     *
     * @return array<string, string>
     */
    public static function parseTextarea(string $textarea): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $textarea) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            $val = trim(substr($line, $eq + 1));
            if ($key === '') {
                continue;
            }
            $out[$key] = $val;
        }
        return $out;
    }

    /**
     * Factory seam for testing — swap in a Mockery double.
     */
    protected function makeApplier(): MicroweberEnvFileWebsiteApply
    {
        return new MicroweberEnvFileWebsiteApply();
    }
}

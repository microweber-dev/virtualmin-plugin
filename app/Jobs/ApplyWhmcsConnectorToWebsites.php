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
use MicroweberPackages\SharedServerScripts\MicroweberWhmcsConnector;
use Throwable;

/**
 * Walks every MicroweberInstallation and writes the WHMCS/SaaS
 * connector settings (`<install>/userfiles/modules/whmcs-connector/
 * settings.json`) via the vendor `MicroweberWhmcsConnector`.
 *
 * In PhyrePanel this lived under "Settings → Website manager
 * (WHMCS/MW SaaS)". The settings.json the connector writes is
 * read by Microweber's `whmcs-connector` module to drive
 * cross-site SaaS features (template propagation, customer-portal
 * synchronisation).
 *
 * Reads the URL from `Setting::get('microweber.whmcs_url')`. If
 * empty, the job logs and returns early — no point apply'ing an
 * empty URL across the cluster.
 *
 * Per-install failures are logged-and-swallowed so one broken
 * install can't block the rest from getting the SaaS connector.
 */
class ApplyWhmcsConnectorToWebsites implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries   = 1;
    public int $timeout = 600;

    public const SETTING_KEY = 'microweber.whmcs_url';

    public function handle(): void
    {
        $url = trim((string) (Setting::get(self::SETTING_KEY, '') ?? ''));
        if ($url === '') {
            Log::info('ApplyWhmcsConnectorToWebsites: no WHMCS URL set; nothing to apply');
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
                Log::warning("ApplyWhmcsConnectorToWebsites: skipping {$install->domain_name} — install path missing: {$installPath}");
                $skipped++;
                continue;
            }

            try {
                $connector = $this->makeConnector();
                $connector->setPath($installPath);
                $connector->setUrl($url);
                $connector->setDomainName($install->domain_name);
                $connector->applySettingsToPath();
                $applied++;
            } catch (Throwable $e) {
                Log::warning("ApplyWhmcsConnectorToWebsites: {$install->domain_name} failed: " . $e->getMessage());
                $failed++;
            }
        }

        Log::info("ApplyWhmcsConnectorToWebsites: applied={$applied} skipped={$skipped} failed={$failed} (total={$installs->count()}) url={$url}");
    }

    /** Factory seam — subclass and override in tests. */
    protected function makeConnector(): MicroweberWhmcsConnector
    {
        return new MicroweberWhmcsConnector();
    }
}

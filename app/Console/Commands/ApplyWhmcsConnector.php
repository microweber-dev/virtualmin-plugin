<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\ApplyWhmcsConnectorToWebsites;
use App\Models\Setting;
use Illuminate\Console\Command;

/**
 * CLI entry point for the WHMCS/SaaS-connector apply fan-out.
 *
 * Reads the operator-set WHMCS URL from
 * `Setting::get('microweber.whmcs_url')` and writes
 * `<install>/userfiles/modules/whmcs-connector/settings.json`
 * into every install via the vendor `MicroweberWhmcsConnector`.
 *
 * Two modes (mirroring `microweber:apply-whitelabel` /
 * `microweber:apply-env-vars`):
 *
 *   php artisan microweber:apply-whmcs-connector              # inline
 *   php artisan microweber:apply-whmcs-connector --queue=true # async
 *
 * If no URL is set, the command warns + returns SUCCESS (no-op).
 */
class ApplyWhmcsConnector extends Command
{
    protected $signature = 'microweber:apply-whmcs-connector
                            {--queue=false : Dispatch to the queue instead of running inline}';

    protected $description = 'Write the WHMCS/SaaS connector settings.json into every Microweber install';

    public function handle(): int
    {
        $queue = filter_var($this->option('queue'), FILTER_VALIDATE_BOOLEAN);

        $url = trim((string) (Setting::get(ApplyWhmcsConnectorToWebsites::SETTING_KEY, '') ?? ''));
        if ($url === '') {
            $this->warn('Setting `' . ApplyWhmcsConnectorToWebsites::SETTING_KEY . '` is empty — nothing to apply.');
            $this->line('Set the WHMCS URL via Microweber → Whitelabel in the dashboard, or:');
            $this->line('  php artisan tinker --execute="App\\Models\\Setting::set(\'microweber.whmcs_url\', \'https://billing.example.com\')"');
            return self::SUCCESS;
        }

        if ($queue) {
            ApplyWhmcsConnectorToWebsites::dispatch();
            $this->info('Dispatched ApplyWhmcsConnectorToWebsites to the queue.');
            return self::SUCCESS;
        }

        $this->info("Applying WHMCS connector ({$url}) to every Microweber install (inline)…");
        (new ApplyWhmcsConnectorToWebsites())->handle();
        $this->info('Done. Per-install outcomes + applied/skipped/failed totals are in the Laravel log.');

        return self::SUCCESS;
    }
}

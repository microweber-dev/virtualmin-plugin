<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\WildcardSslService;
use Illuminate\Console\Command;

/**
 * Set up (or renew) the wildcard SSL cert for the SaaS base domain and
 * install it on the Virtualmin default/catch-all vhost.
 *
 *   php artisan microweber:setup-wildcard-ssl            # issue if missing + install
 *   php artisan microweber:setup-wildcard-ssl --force    # force a renewal
 *   php artisan microweber:setup-wildcard-ssl --status   # show state, no changes
 *   php artisan microweber:setup-wildcard-ssl --staging  # use LE staging (testing)
 *
 * Override the base domain / credentials for a one-off run without
 * touching config (handy on a fresh host before env is wired):
 *   php artisan microweber:setup-wildcard-ssl \
 *     --base-domain=sites.microweber.page \
 *     --cloudflare-credentials=/root/.secrets/cloudflare.ini
 *
 * The Cloudflare API token is read from the credentials file only — it is
 * never passed on the command line, logged, or stored in the DB.
 */
class SetupWildcardSsl extends Command
{
    protected $signature = 'microweber:setup-wildcard-ssl
                            {--force                  : Force a renewal even if a valid cert already exists}
                            {--staging                : Use the Let\'s Encrypt staging environment (testing)}
                            {--status                 : Print current wildcard SSL status and exit}
                            {--base-domain=           : Override config base_domain for this run}
                            {--install-domain=        : Override the Virtualmin domain to install onto}
                            {--cloudflare-credentials= : Override the Cloudflare credentials INI path}';

    protected $description = 'Issue/renew the wildcard SSL cert for the SaaS base domain and install it on the default vhost';

    public function handle(WildcardSslService $svc): int
    {
        // Apply per-run overrides onto the config the service reads.
        foreach ([
            'base_domain' => 'base-domain',
            'install_domain' => 'install-domain',
            'cloudflare_credentials' => 'cloudflare-credentials',
        ] as $cfgKey => $optKey) {
            $val = $this->option($optKey);
            if ($val !== null && $val !== '') {
                config(["virtualmin.wildcard_ssl.{$cfgKey}" => $val]);
            }
        }

        if ($this->option('status')) {
            return $this->printStatus($svc);
        }

        if (! $svc->enabled()) {
            $this->warn('Wildcard SSL is disabled (config virtualmin.wildcard_ssl.enabled=false). Pass --base-domain or enable it first.');
        }

        $this->info('Setting up wildcard SSL for *.'.$svc->baseDomain().' …');

        $result = $svc->setup([
            'force' => (bool) $this->option('force'),
            'staging' => (bool) $this->option('staging'),
        ]);

        foreach ($result['steps'] as $step) {
            $this->line('  • '.$step);
        }

        if (! $result['ok']) {
            $this->error('Failed: '.($result['error'] ?? 'unknown error'));

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('✔ Wildcard SSL is set up.');
        $this->printStatus($svc);

        return self::SUCCESS;
    }

    private function printStatus(WildcardSslService $svc): int
    {
        $s = $svc->status();
        $this->newLine();
        $this->line('<comment>Wildcard SSL status</comment>');
        foreach ([
            'enabled' => 'Enabled',
            'base_domain' => 'Base domain',
            'install_domain' => 'Install (default) vhost',
            'cert_name' => 'Cert name',
            'cert_exists' => 'Cert present',
            'cert_expires' => 'Expires',
            'plugin_installed' => 'dns-cloudflare plugin',
            'credentials_ok' => 'Credentials readable',
            'prefer_for_new_sites' => 'Prefer for new sites',
        ] as $key => $label) {
            $val = $s[$key] ?? null;
            if (is_bool($val)) {
                $val = $val ? 'yes' : 'no';
            }
            $this->line(sprintf('  %-26s %s', $label.':', $val ?? '—'));
        }

        return self::SUCCESS;
    }
}

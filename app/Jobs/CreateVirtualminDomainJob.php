<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\MicroweberInstallationService;
use App\Services\VirtualminCliService;
use App\Services\WildcardSslService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs `virtualmin create-domain` from the queue worker (php-cli)
 * instead of from the request-serving php-fpm process.
 *
 * Why a job and not a sync controller call: `virtualmin create-domain`
 * triggers a system-wide `systemctl restart php8.4-fpm` mid-flight to
 * register the new domain's pool. Our dashboard's pool lives inside
 * that same /etc/php/8.4/fpm/pool.d/ tree, so the restart kills any
 * in-flight HTTP request → 502 Bad Gateway from nginx. Queue workers
 * run under supervisor as plain `php artisan queue:work` (php-cli),
 * which is untouched by the FPM restart.
 *
 * The job is fire-and-watch: the API client is told the create was
 * accepted, then polls `/api/installations?domain=…` to see when the
 * dashboard webhook fires (which happens after the plugin's
 * `feature_setup` finishes laying out MW + flipping the domain to a
 * CGI-family PHP mode — fcgid, else plain cgi — instead of FPM).
 */
class CreateVirtualminDomainJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    /**
     * @param  array<string, string|bool|int|float>  $extra
     */
    public function __construct(
        public string $domain,
        public string $password,
        public array $extra = [],
    ) {}

    public function handle(VirtualminCliService $virtualmin): void
    {
        Log::info("CreateVirtualminDomainJob: starting create-domain for {$this->domain}", [
            'extra_keys' => array_keys($this->extra),
        ]);

        try {
            $result = $virtualmin->createDomain($this->domain, $this->password, $this->extra);
        } catch (Throwable $e) {
            Log::error("CreateVirtualminDomainJob: virtualmin CLI threw for {$this->domain}: ".$e->getMessage());
            throw $e;
        }

        $status = (string) ($result['status'] ?? 'error');
        if ($status !== 'success') {
            $msg = trim((string) ($result['error'] ?? ''));
            if ($msg === '') {
                $msg = trim((string) ($result['output'] ?? ''));
            }
            if ($msg === '') {
                $msg = 'unknown';
            }
            Log::error("CreateVirtualminDomainJob: create-domain failed for {$this->domain}: {$msg}", [
                'exit_code' => $result['exit_code'] ?? null,
            ]);
            throw new \RuntimeException("create-domain failed: {$msg}");
        }

        Log::info("CreateVirtualminDomainJob: create-domain succeeded for {$this->domain}");

        // Flip the domain to the configured CGI-family PHP mode (fcgid,
        // else cgi) so it does not keep a long-lived php-fpm pool. The
        // webmin plugin's feature_setup does this too, but only when the
        // Microweber feature is enabled on the domain — doing it here as
        // well covers API-only creates. Best-effort: never fail a create.
        $this->ensurePhpMode($virtualmin);

        // Prefer the shared wildcard cert over per-host Let's Encrypt
        // issuance when we already have one that covers this subdomain.
        // This gives the new site valid HTTPS immediately (no HTTP-01
        // round-trip or LE rate-limit exposure). Best-effort: a failure
        // here just means the site keeps whatever cert the Virtualmin
        // template issued, so never fail the create over it.
        try {
            $wildcard = app(WildcardSslService::class);
            if ($wildcard->preferForNewSites() && $wildcard->certExists() && $wildcard->covers($this->domain)) {
                $res = $wildcard->installOnDomain($this->domain);
                if ($res['ok']) {
                    Log::info("CreateVirtualminDomainJob: installed shared wildcard cert onto {$this->domain}");
                } else {
                    Log::warning("CreateVirtualminDomainJob: wildcard install onto {$this->domain} skipped: {$res['message']}");
                }
            }
        } catch (Throwable $e) {
            Log::warning("CreateVirtualminDomainJob: wildcard install threw for {$this->domain}: ".$e->getMessage());
        }

        // Post-create: generate a per-domain DKIM key so outgoing mail
        // is signed. Server-wide DKIM should already be on (the install
        // script enables it during dashboard provisioning); if it
        // isn't, this is best-effort — log + continue rather than fail
        // the create. The domain user can still send mail without DKIM,
        // it'll just lack the signature. Operators can re-run the
        // generate via the Filament Domains page's DKIM action.
        try {
            $dkim = $virtualmin->generateDkimKey($this->domain);
            $dkimStatus = (string) ($dkim['status'] ?? 'error');
            if ($dkimStatus === 'success') {
                Log::info("CreateVirtualminDomainJob: DKIM key generated for {$this->domain}");
            } else {
                $dkimMsg = trim((string) ($dkim['error'] ?? '')) ?: trim((string) ($dkim['output'] ?? '')) ?: 'unknown';
                Log::warning("CreateVirtualminDomainJob: DKIM generate failed for {$this->domain}: {$dkimMsg}");
            }
        } catch (Throwable $e) {
            Log::warning("CreateVirtualminDomainJob: DKIM generate threw for {$this->domain}: ".$e->getMessage());
        }

        $this->registerCreatedDomain($virtualmin);
    }

    /**
     * Flip the freshly-created domain to the configured PHP execution
     * mode. `virtualmin.php_default_mode` is a space-separated, ordered
     * preference list (e.g. "fcgid cgi"): we try `modify-web --mode <m>`
     * for each and stop at the first that sticks, so a host without
     * fcgid falls back to cgi. An empty list (or one that only names the
     * create-domain default) leaves the domain untouched.
     *
     * Best-effort by design — a mode flip failing never fails the create
     * (the site still serves, just under whatever mode create-domain
     * left it in).
     */
    private function ensurePhpMode(VirtualminCliService $virtualmin): void
    {
        $preference = (string) config('virtualmin.php_default_mode', '');
        $modes = array_values(array_filter(
            preg_split('/\s+/', trim($preference)) ?: [],
            static fn (string $m): bool => $m !== '',
        ));

        if ($modes === []) {
            return;
        }

        $lastError = null;
        foreach ($modes as $mode) {
            try {
                $res = $virtualmin->setPhpMode($this->domain, $mode);
                if ((string) ($res['status'] ?? 'error') === 'success') {
                    Log::info("CreateVirtualminDomainJob: set PHP mode '{$mode}' for {$this->domain}");

                    return;
                }
                $lastError = trim((string) ($res['error'] ?? '')) ?: trim((string) ($res['output'] ?? '')) ?: 'unknown';
            } catch (Throwable $e) {
                $lastError = $e->getMessage();
            }
            Log::warning("CreateVirtualminDomainJob: PHP mode '{$mode}' did not stick for {$this->domain}: {$lastError}");
        }

        Log::warning("CreateVirtualminDomainJob: no PHP mode applied for {$this->domain} (tried: ".implode(' ', $modes).")");
    }

    /**
     * Record just this domain. The webhook does the same upsert when
     * Virtualmin fires `installed`; panel-created domains do not always
     * get that webhook, and a full /home scan is too slow to be the
     * fallback. A lookup failure does not fail the create.
     */
    private function registerCreatedDomain(VirtualminCliService $virtualmin): void
    {
        try {
            $user = $virtualmin->getDomainUser($this->domain);
            $home = $virtualmin->getDomainHome($this->domain);
            if (! is_string($user) || $user === '' || ! is_string($home) || $home === '') {
                Log::warning("CreateVirtualminDomainJob: skipped install register for {$this->domain} — user or home missing");

                return;
            }

            app(MicroweberInstallationService::class)->onDomainCreated($this->domain, $user, $home);
            Log::info("CreateVirtualminDomainJob: registered installation for {$this->domain}");
        } catch (Throwable $e) {
            Log::warning("CreateVirtualminDomainJob: install register failed for {$this->domain}: ".$e->getMessage());
        }
    }
}

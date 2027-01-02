<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * Obtains and maintains a single wildcard SSL certificate for the SaaS
 * base domain (e.g. `*.sites.microweber.page` + the apex) and installs
 * it on the Virtualmin default/catch-all vhost.
 *
 * Why this exists: every hosted site is a subdomain of the base domain
 * and DNS is a wildcard, so ANY subdomain — unprovisioned, a typo, or a
 * brand-new site before its own cert issues — resolves to this host and
 * falls through to Apache's default vhost. Without a matching cert the
 * browser shows a "connection is not private" warning. One wildcard cert
 * on the default vhost covers them all and avoids Let's Encrypt's
 * per-registered-domain rate limit that per-site issuance hits at scale.
 *
 * Wildcards require the ACME DNS-01 challenge. DNS is on Cloudflare, so
 * this drives certbot's dns-cloudflare plugin with a scoped API token in
 * a root-owned 0600 credentials file (never in config or the DB).
 *
 * All the heavy lifting is idempotent: {@see setup()} installs the plugin
 * if missing, issues the cert if absent (or renews with --force when
 * asked), installs it on the default vhost, and registers a renewal
 * deploy hook so the Virtualmin copy of the cert is refreshed on every
 * auto-renewal.
 *
 * Config lives under `config('virtualmin.wildcard_ssl')`.
 */
class WildcardSslService
{
    public function __construct(
        private readonly VirtualminCliService $virtualmin,
    ) {}

    /**
     * @return array<string, mixed>
     */
    private function config(): array
    {
        /** @var array<string, mixed> $cfg */
        $cfg = (array) config('virtualmin.wildcard_ssl', []);

        return $cfg;
    }

    public function enabled(): bool
    {
        return (bool) ($this->config()['enabled'] ?? false);
    }

    public function preferForNewSites(): bool
    {
        return (bool) ($this->config()['prefer_for_new_sites'] ?? false);
    }

    /**
     * The base domain all sites live under. Falls back to the Virtualmin
     * default (catch-all) vhost's ServerName when not configured.
     */
    public function baseDomain(): string
    {
        $base = trim((string) ($this->config()['base_domain'] ?? ''));
        if ($base !== '') {
            return ltrim($base, '*.');
        }

        return $this->detectDefaultVhostDomain() ?? '';
    }

    /** Virtualmin domain the wildcard is installed onto (the catch-all vhost). */
    public function installDomain(): string
    {
        $d = trim((string) ($this->config()['install_domain'] ?? ''));

        return $d !== '' ? $d : $this->baseDomain();
    }

    public function certName(): string
    {
        return $this->baseDomain().'-wildcard';
    }

    public function livePath(): string
    {
        return '/etc/letsencrypt/live/'.$this->certName();
    }

    /**
     * True when a wildcard cert for the configured base domain exists on
     * disk — i.e. we "have a wildcard" the prefer-for-new-sites path can
     * install instead of issuing per-host.
     */
    public function certExists(): bool
    {
        $base = $this->baseDomain();
        if ($base === '') {
            return false;
        }

        return File::exists($this->livePath().'/fullchain.pem')
            && File::exists($this->livePath().'/privkey.pem');
    }

    /**
     * Does the wildcard cover this fully-qualified host? True for the apex
     * and any single-label subdomain of the base domain (what a wildcard
     * `*.base` matches — one level, not nested).
     */
    public function covers(string $host): bool
    {
        $base = strtolower(trim($this->baseDomain(), '.'));
        $host = strtolower(trim($host, '.'));
        if ($base === '' || $host === '') {
            return false;
        }
        if ($host === $base) {
            return true;
        }
        if (! str_ends_with($host, '.'.$base)) {
            return false;
        }
        $label = substr($host, 0, -(strlen($base) + 1));

        // Wildcard matches exactly one label (no dots).
        return $label !== '' && ! str_contains($label, '.');
    }

    public function credentialsPath(): string
    {
        return (string) ($this->config()['cloudflare_credentials'] ?? '');
    }

    public function credentialsReadable(): bool
    {
        $p = $this->credentialsPath();

        return $p !== '' && is_file($p) && is_readable($p);
    }

    /**
     * Full status snapshot for the dashboard / CLI, no side effects.
     *
     * @return array<string, mixed>
     */
    public function status(): array
    {
        $base = $this->baseDomain();
        $expiry = null;
        if ($this->certExists()) {
            $expiry = $this->certExpiry();
        }

        return [
            'enabled' => $this->enabled(),
            'base_domain' => $base,
            'install_domain' => $this->installDomain(),
            'cert_name' => $this->certName(),
            'cert_exists' => $this->certExists(),
            'cert_expires' => $expiry,
            'plugin_installed' => $this->dnsPluginInstalled(),
            'credentials_ok' => $this->credentialsReadable(),
            'prefer_for_new_sites' => $this->preferForNewSites(),
        ];
    }

    /**
     * End-to-end idempotent setup. Returns a structured result the caller
     * (command or Filament action) can render.
     *
     * @param  array{force?: bool, staging?: bool}  $opts
     * @return array{ok: bool, steps: array<int, string>, error?: string, status: array<string, mixed>}
     */
    public function setup(array $opts = []): array
    {
        $steps = [];
        $force = (bool) ($opts['force'] ?? false);
        $staging = (bool) ($opts['staging'] ?? false);

        $base = $this->baseDomain();
        if ($base === '') {
            return ['ok' => false, 'steps' => $steps, 'error' => 'base_domain is not set and could not be detected from the default vhost', 'status' => $this->status()];
        }
        if (! $this->credentialsReadable()) {
            return ['ok' => false, 'steps' => $steps, 'error' => "Cloudflare credentials file not readable at {$this->credentialsPath()}", 'status' => $this->status()];
        }

        // 1. Ensure the certbot dns-cloudflare plugin is present.
        if (! $this->dnsPluginInstalled()) {
            $steps[] = 'Installing certbot-dns-cloudflare plugin';
            $install = $this->installDnsPlugin();
            if (! $install) {
                return ['ok' => false, 'steps' => $steps, 'error' => 'Failed to install certbot-dns-cloudflare plugin', 'status' => $this->status()];
            }
        } else {
            $steps[] = 'certbot-dns-cloudflare plugin already present';
        }

        // 2. Write the renewal deploy hook (reinstall into Virtualmin + reload).
        $this->writeDeployHook();
        $steps[] = 'Wrote renewal deploy hook '.$this->deployHookPath();

        // 3. Issue (or renew) the wildcard cert via DNS-01.
        if ($this->certExists() && ! $force) {
            $steps[] = 'Wildcard cert already exists (use force to renew): '.$this->certName();
        } else {
            $steps[] = ($this->certExists() ? 'Renewing' : 'Issuing').' wildcard cert for *.'.$base;
            $issue = $this->runCertbotIssue($force, $staging);
            if (! $issue['ok']) {
                return ['ok' => false, 'steps' => $steps, 'error' => 'certbot failed: '.$issue['message'], 'status' => $this->status()];
            }
        }

        // 4. Install the wildcard onto the default/catch-all vhost.
        $installDomain = $this->installDomain();
        $res = $this->installOnDomain($installDomain);
        if (! $res['ok']) {
            return ['ok' => false, 'steps' => $steps, 'error' => "install-cert onto {$installDomain} failed: ".$res['message'], 'status' => $this->status()];
        }
        $steps[] = "Installed wildcard onto default vhost: {$installDomain}";

        // 5. When new sites should prefer the shared wildcard, stop Virtualmin
        // from auto-requesting a throwaway per-domain Let's Encrypt cert on every
        // create (auto_letsencrypt=1). Each such request is later overwritten by
        // the wildcard install, so it buys nothing but burns the LE rate limit
        // (50 certs/registered-domain/week). Turning it off means new domains get
        // a self-signed cert at create time, immediately replaced by the wildcard.
        // default_domain_ssl stays on so the SSL vhost still exists to install into.
        if ($this->preferForNewSites()) {
            $r = $this->disableVirtualminAutoLetsEncrypt();
            $steps[] = $r['ok']
                ? 'Disabled Virtualmin per-domain auto-Let\'s Encrypt (auto_letsencrypt=0)'
                : 'Could not disable per-domain auto-Let\'s Encrypt: '.$r['message'];
        }

        return ['ok' => true, 'steps' => $steps, 'status' => $this->status()];
    }

    /**
     * Force `auto_letsencrypt=0` in Virtualmin's global config so create-domain
     * does not request a per-domain LE cert (the wildcard install provides HTTPS).
     * Idempotent; best-effort. Returns ['ok'=>bool,'message'=>string].
     *
     * @return array{ok: bool, message: string}
     */
    public function disableVirtualminAutoLetsEncrypt(): array
    {
        $cfg = '/etc/webmin/virtual-server/config';
        if (! File::exists($cfg)) {
            return ['ok' => false, 'message' => "config not found at {$cfg}"];
        }
        $body = (string) File::get($cfg);
        if (preg_match('/^auto_letsencrypt=0$/m', $body)) {
            return ['ok' => true, 'message' => 'already 0'];
        }
        if (preg_match('/^auto_letsencrypt=.*$/m', $body)) {
            $body = preg_replace('/^auto_letsencrypt=.*$/m', 'auto_letsencrypt=0', $body);
        } else {
            $body = rtrim($body, "\n")."\nauto_letsencrypt=0\n";
        }
        try {
            File::put($cfg, $body);
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
        // Webmin re-reads its config per operation; a reload is belt-and-braces.
        Process::timeout(30)->run('systemctl reload webmin 2>/dev/null || /etc/webmin/restart >/dev/null 2>&1');

        return ['ok' => true, 'message' => 'set to 0'];
    }

    /**
     * Install the existing wildcard cert onto a specific Virtualmin domain
     * (the default vhost, or a freshly created site when prefer-for-new-
     * sites is on). No-op-safe: returns ok=false with a message if the
     * cert isn't present yet.
     *
     * @return array{ok: bool, message: string}
     */
    public function installOnDomain(string $domain): array
    {
        if (! $this->certExists()) {
            return ['ok' => false, 'message' => 'wildcard cert does not exist yet'];
        }
        $live = $this->livePath();
        $result = $this->virtualmin->installCert(
            $domain,
            $live.'/cert.pem',
            $live.'/privkey.pem',
            $live.'/chain.pem',
        );
        $ok = ($result['status'] ?? 'error') === 'success';
        $msg = trim((string) ($result['error'] ?? '')) ?: trim((string) ($result['output'] ?? ''));

        if ($ok) {
            Log::info("WildcardSslService: installed wildcard cert onto {$domain}");
        } else {
            Log::warning("WildcardSslService: install-cert onto {$domain} failed: {$msg}");
        }

        return ['ok' => $ok, 'message' => $msg];
    }

    // ================================================================
    // Internals
    // ================================================================

    private function certbot(): string
    {
        return (string) ($this->config()['certbot_path'] ?? 'certbot');
    }

    private function deployHookPath(): string
    {
        return (string) ($this->config()['deploy_hook_path'] ?? '/usr/local/sbin/mw-wildcard-cert-deploy.sh');
    }

    private function dnsPluginInstalled(): bool
    {
        $r = Process::timeout(30)->run($this->certbot().' plugins 2>/dev/null');

        return $r->successful() && str_contains(strtolower($r->output()), 'dns-cloudflare');
    }

    private function installDnsPlugin(): bool
    {
        $r = Process::timeout(300)->env(['DEBIAN_FRONTEND' => 'noninteractive'])
            ->run('apt-get install -y python3-certbot-dns-cloudflare');
        if (! $r->successful()) {
            Log::error('WildcardSslService: apt install certbot-dns-cloudflare failed: '.$r->errorOutput());
        }

        return $this->dnsPluginInstalled();
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function runCertbotIssue(bool $force, bool $staging): array
    {
        $cfg = $this->config();
        $base = $this->baseDomain();
        $keyType = strtolower((string) ($cfg['key_type'] ?? 'ecdsa')) === 'rsa' ? 'rsa' : 'ecdsa';
        $email = trim((string) ($cfg['email'] ?? ''));
        $prop = (int) ($cfg['propagation_seconds'] ?? 30);
        $creds = $this->credentialsPath();

        $args = [
            $this->certbot(), 'certonly',
            '--dns-cloudflare',
            '--dns-cloudflare-credentials', $creds,
            '--dns-cloudflare-propagation-seconds', (string) $prop,
            '-d', '*.'.$base,
            '-d', $base,
            '--key-type', $keyType,
            '--cert-name', $this->certName(),
            '--deploy-hook', $this->deployHookPath(),
            '--non-interactive', '--agree-tos',
        ];
        if ($keyType === 'ecdsa') {
            $args[] = '--elliptic-curve';
            $args[] = 'secp384r1';
        }
        if ($email !== '') {
            $args[] = '--email';
            $args[] = $email;
        } else {
            $args[] = '--register-unsafely-without-email';
        }
        if ($force) {
            $args[] = '--force-renewal';
        }
        if ($staging) {
            $args[] = '--staging';
        }

        $cmd = implode(' ', array_map('escapeshellarg', $args));
        Log::info('WildcardSslService: '.$cmd);
        $r = Process::timeout(300)->run($cmd);

        if (! $r->successful()) {
            $out = trim($r->errorOutput()."\n".$r->output());
            // Surface only the actionable tail (strip the cloudflare lib deprecation spam).
            $tail = collect(preg_split('/\r?\n/', $out))
                ->reject(fn ($l) => $l === '' || str_contains($l, '!!') || str_contains($l, 'self.cf') || str_contains($l, 'PendingDeprecationWarning'))
                ->take(-6)->implode(' | ');

            return ['ok' => false, 'message' => $tail ?: 'certbot exited '.$r->exitCode()];
        }

        return ['ok' => true, 'message' => 'issued'];
    }

    /**
     * Write the renewal deploy-hook script. certbot runs it after each
     * successful renewal (registered via --deploy-hook); it reinstalls the
     * refreshed cert into Virtualmin (which keeps its own copy) and reloads
     * Apache. Scoped to this lineage via $RENEWED_LINEAGE so it no-ops when
     * some other cert renews.
     */
    private function writeDeployHook(): void
    {
        $hookPath = $this->deployHookPath();
        $live = $this->livePath();
        $certName = $this->certName();
        $domain = $this->installDomain();

        $script = <<<BASH
#!/bin/bash
# Managed by Microweber virtualmin-plugin WildcardSslService — do not edit by hand.
# Reinstall the renewed wildcard cert into the Virtualmin default vhost and reload Apache.
set -e
LIVE="{$live}"
case "\$RENEWED_LINEAGE" in
  *{$certName}*) ;;
  "") ;;                 # manual run with no lineage -> proceed
  *) exit 0 ;;            # a different cert renewed -> ignore
esac
virtualmin install-cert --domain "{$domain}" \\
  --cert "\$LIVE/cert.pem" --key "\$LIVE/privkey.pem" --ca "\$LIVE/chain.pem" >/dev/null 2>&1 || true
systemctl reload apache2 >/dev/null 2>&1 || true

BASH;

        File::put($hookPath, $script);
        @chmod($hookPath, 0700);
    }

    private function detectDefaultVhostDomain(): ?string
    {
        // The catch-all vhost is the first-loaded SSL vhost; Virtualmin
        // names its conf `0-<domain>.conf`. apachectl reports it as
        // "default server <domain>".
        $r = Process::timeout(30)->run('apachectl -S 2>/dev/null');
        if ($r->successful() && preg_match('/default server\s+(\S+)/', $r->output(), $m)) {
            return trim($m[1]);
        }

        return null;
    }

    private function certExpiry(): ?string
    {
        $file = $this->livePath().'/cert.pem';
        if (! is_file($file)) {
            return null;
        }
        $r = Process::timeout(15)->run('openssl x509 -enddate -noout -in '.escapeshellarg($file));
        if ($r->successful() && preg_match('/notAfter=(.+)/', trim($r->output()), $m)) {
            return trim($m[1]);
        }

        return null;
    }
}

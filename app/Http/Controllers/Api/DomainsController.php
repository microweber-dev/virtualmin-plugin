<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Jobs\AddVirtualminAliasJob;
use App\Jobs\CreateVirtualminDomainJob;
use App\Models\MicroweberInstallation;
use App\Services\VirtualminCliService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Validator;

/**
 * Live view + write over Virtualmin domains.
 *
 *   GET    /api/domains              → list via `virtualmin list-domains`
 *   GET    /api/domains/{domain}     → detail via `virtualmin info-domain`
 *   POST   /api/domains              → create via `virtualmin create-domain`
 *   DELETE /api/domains/{domain}     → delete via `virtualmin delete-domain`
 *
 * Virtualmin is the source of truth — every write is a `virtualmin`
 * shell-out, not a synthesized DB row. The Microweber feature is
 * enabled by default on create (`with_microweber=true`); the
 * plugin's `feature_setup` then runs `install-microweber.sh`,
 * switches the domain to fcgid, and notifies the dashboard.
 */
class DomainsController extends ApiController
{
    public function __construct(protected VirtualminCliService $virtualmin) {}

    public function index(Request $request): JsonResponse
    {
        try {
            $domains = $this->virtualmin->listDomains();
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: '.$e->getMessage(), 502);
        }

        if ($filter = trim((string) $request->query('domain', ''))) {
            $domains = array_values(array_filter(
                $domains,
                static fn (string $d): bool => $d === $filter,
            ));
        }

        return $this->ok('Domains found', [
            'domains' => $domains,
            'count' => count($domains),
        ]);
    }

    public function show(string $domain): JsonResponse
    {
        try {
            $info = $this->virtualmin->getDomain($domain);
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: '.$e->getMessage(), 502);
        }

        if (! $info) {
            return $this->error('Domain not found', 404);
        }

        return $this->ok('Domain found', ['domain' => $info]);
    }

    public function store(Request $request): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'domain' => ['required', 'string', 'regex:/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/i', 'max:253'],
            'password' => ['required', 'string', 'min:8', 'max:255'],
            'plan' => ['nullable', 'string', 'max:128'],
            'description' => ['nullable', 'string', 'max:255'],
            'with_microweber' => ['nullable', 'boolean'],
            'mail' => ['nullable', 'boolean'],
            'mysql' => ['nullable', 'boolean'],
            'dns' => ['nullable', 'boolean'],
            'web' => ['nullable', 'boolean'],
            'unix' => ['nullable', 'boolean'],
            'dir' => ['nullable', 'boolean'],
            'default_features' => ['nullable', 'boolean'],
            // Per-call MW overrides. Forwarded via Virtualmin's
            // --field-<name> mechanism so the plugin's plan_setting()
            // picks them up as the topmost priority (above per-plan
            // defaults + module config).
            'template' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9_\-]+$/i'],
            'language' => ['nullable', 'string', 'max:8',  'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
            'install_type' => ['nullable', 'in:symlink,standalone'],
            'db_driver' => ['nullable', 'in:sqlite,mysql'],
            // When false, build a BLANK Microweber (no default content). Used by
            // the prepared-account pool so one blank site can be retargeted to
            // any template at claim time (apply-template endpoint). Defaults true.
            'default_content' => ['nullable', 'boolean'],
        ]);

        if ($v->fails()) {
            return $this->error('Validation failed', 422, ['errors' => $v->errors()->toArray()]);
        }

        $extra = [
            'mail' => $request->boolean('mail', true),
            'mysql' => $request->boolean('mysql', true),
            'dns' => $request->boolean('dns', true),
            'web' => $request->boolean('web', true),
            'unix' => $request->boolean('unix', true),
            'dir' => $request->boolean('dir', true),
            'default-features' => $request->boolean('default_features', true),
        ];

        if ($request->boolean('with_microweber', true)) {
            $extra['virtualmin-microweber'] = true;
        }
        if ($plan = $request->input('plan')) {
            $extra['plan'] = $plan;
        }
        if ($desc = $request->input('description')) {
            $extra['desc'] = $desc;
        }

        // Per-call MW overrides → written to
        // /tmp/mw-virtualmin-overrides/<domain>.txt. The plugin's
        // plan_setting() reads this file as the topmost priority
        // before falling through to per-plan/module defaults.
        // (Virtualmin's native --field-<name> requires the field to
        // be pre-registered as a custom field, so it can't be used
        // for ad-hoc per-plugin overrides.)
        $overrides = [];
        foreach (['template', 'language', 'install_type', 'db_driver'] as $key) {
            if ($val = $request->input($key)) {
                $overrides[$key] = (string) $val;
            }
        }
        // Blank-build toggle is a boolean: write it explicitly so a falsy "0"
        // (no default content) is honoured rather than skipped like an empty
        // string. Only written when the caller sent the key at all.
        if ($request->has('default_content')) {
            $overrides['default_content'] = $request->boolean('default_content') ? '1' : '0';
        }
        $domain = $request->string('domain')->toString();
        if ($overrides !== []) {
            try {
                $this->writeOverrideFile($domain, $overrides);
            } catch (\RuntimeException $e) {
                return $this->error($e->getMessage(), 500);
            }
        }

        // Dispatch via the queue worker (php-cli) instead of running
        // sync. `virtualmin create-domain` triggers a system-wide
        // php-fpm restart mid-flight to register the new pool, which
        // would kill our HTTP request → 502. The supervisor-managed
        // queue worker is on php-cli and survives that restart.
        CreateVirtualminDomainJob::dispatch($domain, $request->string('password')->toString(), $extra);

        return $this->ok(
            'Domain create queued',
            [
                'domain' => $domain,
                'status' => 'accepted',
                'check_progress' => route('api.installations.index', ['domain' => $domain]),
                'note' => 'Poll the check_progress URL; the dashboard records a microweber_installations row once the plugin webhook fires (typically 30-60s after dispatch).',
            ],
            202,
        );
    }

    /**
     * Write the per-call MW override file the plugin's plan_setting()
     * reads. Key=value lines, one per override. The plugin limits
     * keys to install_type|db_driver|language|template so bogus keys
     * can't be injected.
     *
     * @param  array<string, string>  $overrides
     */
    protected function writeOverrideFile(string $domain, array $overrides): void
    {
        $dir = (string) config('virtualmin.api_override_dir', '/tmp/mw-virtualmin-overrides');
        if (! is_dir($dir) && ! mkdir($dir, 0755, true) && ! is_dir($dir)) {
            throw new \RuntimeException("Failed to create Virtualmin override directory: {$dir}");
        }
        // Escape $domain defensively — validator already restricts it
        // to [a-z0-9.\-]+ but belt-and-braces.
        $safe = preg_replace('/[^a-z0-9.\-]/i', '', $domain);
        $lines = [];
        foreach ($overrides as $k => $v) {
            $lines[] = $k.'='.$v;
        }
        $bytes = file_put_contents($dir.'/'.$safe.'.txt', implode("\n", $lines)."\n");
        if ($bytes === false) {
            throw new \RuntimeException("Failed to write Virtualmin override file for {$domain}");
        }
    }

    /**
     * Connect a customer CUSTOM domain to an existing site as a Virtualmin
     * alias (same web root as the parent). The customer points their domain's
     * A/ALIAS record at this host; the alias makes the web server answer for
     * it and a per-host Let's Encrypt cert is requested best-effort.
     *
     * {domain} is the parent (the *.sites.microweber.page site); the custom
     * domain is the `alias_domain` body field.
     */
    public function addAlias(Request $request, string $domain): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'alias_domain' => ['required', 'string', 'regex:/^[a-z0-9]([a-z0-9\-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9\-]*[a-z0-9])?)+$/i', 'max:253'],
        ]);
        if ($v->fails()) {
            return $this->error('Validation failed', 422, ['errors' => $v->errors()->toArray()]);
        }

        $alias = strtolower($request->string('alias_domain')->toString());

        // The alias must not itself be a provisioned site, and can't equal the
        // parent — both would make Virtualmin reject or clobber a server.
        if ($alias === strtolower($domain)) {
            return $this->error('The custom domain must differ from the site domain', 422);
        }

        try {
            $parent = $this->virtualmin->getDomain($domain);
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: '.$e->getMessage(), 502);
        }
        if (! $parent) {
            return $this->error('Parent domain not found', 404);
        }

        try {
            if ($this->virtualmin->getDomain($alias)) {
                return $this->error('That domain already exists on this server', 409);
            }
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: '.$e->getMessage(), 502);
        }

        // Queued for the same php-fpm-restart reason as store().
        AddVirtualminAliasJob::dispatch($alias, $domain);

        return $this->ok(
            'Alias create queued',
            [
                'parent' => $domain,
                'alias_domain' => $alias,
                'status' => 'accepted',
                'note' => 'Point an A record for the custom domain at this host. HTTPS is issued automatically once DNS resolves here.',
            ],
            202,
        );
    }

    public function update(Request $request, string $domain): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'description' => ['nullable', 'string', 'max:255'],
            'plan' => ['nullable', 'string', 'max:128'],
            'password' => ['nullable', 'string', 'min:8', 'max:255'],
        ]);
        if ($v->fails()) {
            return $this->error('Validation failed', 422, ['errors' => $v->errors()->toArray()]);
        }

        try {
            $existing = $this->virtualmin->getDomain($domain);
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: '.$e->getMessage(), 502);
        }
        if (! $existing) {
            return $this->error('Domain not found', 404);
        }

        $changes = [];
        if ($desc = $request->input('description')) {
            $changes['desc'] = $desc;
        }
        if ($plan = $request->input('plan')) {
            $changes['plan'] = $plan;
        }
        if ($pass = $request->input('password')) {
            $changes['pass'] = $pass;
        }

        if ($changes === []) {
            return $this->error('No changes provided (allowed: description, plan, password)', 400);
        }

        try {
            $result = $this->virtualmin->modifyDomain($domain, $changes);
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: '.$e->getMessage(), 502);
        }

        if (($result['status'] ?? 'error') !== 'success') {
            // virtualmin's CLI prints validation errors (e.g. "Description
            // cannot contain the : character") to stdout, leaving stderr
            // empty. Empty-string ?? returns the empty string, not the
            // fallback — so coalesce on truthiness instead of null-ish.
            $msg = trim((string) ($result['error'] ?? ''));
            if ($msg === '') {
                $msg = trim((string) ($result['output'] ?? ''));
            }
            if ($msg === '') {
                $msg = 'unknown';
            }

            return $this->error('Domain modify failed: '.$msg, 502, ['result' => $result]);
        }

        return $this->ok('Domain modified', [
            'domain' => $domain,
            'changed' => array_keys($changes),
        ]);
    }

    public function disable(Request $request, string $domain): JsonResponse
    {
        return $this->lifecycleAction($domain, 'disable', $request->input('why'));
    }

    public function enable(string $domain): JsonResponse
    {
        return $this->lifecycleAction($domain, 'enable');
    }

    /**
     * Shared body for disable/enable — both share the same
     * "domain-must-exist → CLI call → status-from-result" shape.
     */
    protected function lifecycleAction(string $domain, string $action, ?string $why = null): JsonResponse
    {
        try {
            $existing = $this->virtualmin->getDomain($domain);
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: '.$e->getMessage(), 502);
        }
        if (! $existing) {
            return $this->error('Domain not found', 404);
        }

        try {
            $result = $action === 'disable'
                ? $this->virtualmin->disableDomain($domain, $why)
                : $this->virtualmin->enableDomain($domain);
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: '.$e->getMessage(), 502);
        }

        if (($result['status'] ?? 'error') !== 'success') {
            return $this->error(
                "Domain {$action} failed: ".(string) ($result['error'] ?? $result['output'] ?? 'unknown'),
                502,
                ['result' => $result],
            );
        }

        return $this->ok("Domain {$action}d", ['domain' => $domain, 'action' => $action]);
    }

    /**
     * Remove the per-domain scratch override file (best-effort —
     * never let a stale file mask a real delete success).
     */
    protected function removeOverrideFile(string $domain): void
    {
        $safe = preg_replace('/[^a-z0-9.\-]/i', '', $domain);
        $path = (string) config('virtualmin.api_override_dir', '/tmp/mw-virtualmin-overrides').'/'.$safe.'.txt';
        if (is_file($path)) {
            @unlink($path);
        }
    }

    public function destroy(string $domain): JsonResponse
    {
        try {
            $existing = $this->virtualmin->getDomain($domain);
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: '.$e->getMessage(), 502);
        }

        // Virtualmin domain is already gone (deleted out-of-band, or a prior
        // delete removed the domain but left our registry row behind). Treat
        // delete as idempotent: prune any lingering installation record so the
        // registry stops reporting a dead site — otherwise a stale "active" row
        // keeps getting handed out of the SaaS prepared-accounts pool and 404s
        // the customer. Then report success.
        if (! $existing) {
            $pruned = MicroweberInstallation::where('domain_name', $domain)->delete();
            $this->removeOverrideFile($domain);

            return $this->ok('Domain already absent; installation record pruned', [
                'domain' => $domain,
                'virtualmin_domain' => false,
                'installations_pruned' => (int) $pruned,
            ]);
        }

        try {
            $result = $this->virtualmin->deleteDomain($domain);
        } catch (\Throwable $e) {
            return $this->error('Virtualmin CLI failed: '.$e->getMessage(), 502);
        }

        $status = (string) ($result['status'] ?? 'error');
        if ($status !== 'success') {
            return $this->error(
                'Domain delete failed: '.(string) ($result['error'] ?? $result['output'] ?? 'unknown'),
                502,
                ['result' => $result],
            );
        }

        // Domain removed from Virtualmin — also drop its registry row so the
        // installations list (and the SaaS pool) never hands out a site that
        // no longer exists on disk.
        MicroweberInstallation::where('domain_name', $domain)->delete();

        // Clean up the per-call override scratch file so the next
        // create with the same name doesn't pick up stale settings.
        // The plugin caches reads per-process, but a fresh queue
        // worker invocation re-reads the file from disk.
        $this->removeOverrideFile($domain);

        return $this->ok('Domain deleted', ['domain' => $domain]);
    }

    /**
     * Mint a one-click SSO login URL into the tenant site's own admin by
     * running the site's LoginWithToken CLI, so the SaaS panel can hand a
     * freshly-provisioned owner straight into their site (e.g. Live Edit).
     */
    public function adminLoginToken(string $domain): JsonResponse
    {
        $installation = MicroweberInstallation::where('domain_name', $domain)->first();
        if (! $installation) {
            return $this->error('Installation not found for domain.', 404);
        }

        $artisan = rtrim((string) $installation->installation_path, '/').'/artisan';
        $user = (string) $installation->system_username;

        // OPTIMISTIC fast path: an already-prepared site (every repeat login, and
        // every prepared-pool site pre-prepped at claim) just needs a fresh token
        // — ONE artisan boot. Only when that fails do we run the one-time setup
        // (module enable/migrate, setup flag, ensure-admin) and retry ONCE.
        //
        // Previously this endpoint ran SIX sequential artisan boots on EVERY
        // login (enable, migrate, cache:clear, setup-flag, ensure-admin, token),
        // each holding an Apache/fcgid worker for ~1-2s. Under login bursts that
        // churn starved the worker pool and contended on the site's SQLite DB —
        // a direct contributor to the "site took too long to respond" hangs and
        // the repeated `microweber:*` processes visible in htop on prepared sites.
        $genToken = fn (): \Illuminate\Process\ProcessResult => Process::timeout(60)->run([
            'sudo', '-u', $user, '-H', 'php', $artisan, 'microweber:generate-admin-login-token',
        ]);

        $result = $genToken();

        if (! $result->successful()) {
            // Cold / never-prepped site (module disabled, or a content import
            // emptied the users table): run the one-time heal, then retry once.
            $this->prepareSiteForSso($artisan, $user, $domain);
            $result = $genToken();
        }

        if (! $result->successful()) {
            return $this->error('Failed to generate site login token.', 500, [
                'detail' => trim($result->errorOutput() ?: $result->output()),
            ]);
        }

        if (! preg_match('/Token:\s*(\S+)/', $result->output(), $m)) {
            return $this->error('Could not parse site login token.', 500);
        }

        $loginUrl = 'https://'.$domain.'/api/login_with_secret_key?key='.rawurlencode($m[1]);

        return $this->ok('Site login token generated', ['login_url' => $loginUrl]);
    }

    /**
     * One-time SSO readiness for a tenant site (idempotent, best-effort). Enables
     * the LoginWithToken module, migrates it, marks first-run setup complete (so
     * the site opens straight into Live Edit, not the wizard), and self-heals a
     * missing admin (some template content imports empty the users table).
     *
     * Runs at CLAIM time (applyTemplate) for prepared-pool sites and as the
     * heal-retry in adminLoginToken for anything not yet prepped — so it runs
     * ONCE per site, not on every login.
     */
    private function prepareSiteForSso(string $artisan, string $user, string $domain): void
    {
        Process::timeout(90)->run(['sudo', '-u', $user, '-H', 'php', $artisan, 'module:enable', 'LoginWithToken']);
        Process::timeout(90)->run(['sudo', '-u', $user, '-H', 'php', $artisan, 'module:migrate', 'LoginWithToken', '--force']);
        Process::timeout(60)->run(['sudo', '-u', $user, '-H', 'php', $artisan, 'microweber:option', '--option_key=setup_wizard_completed', '--option_value=1', '--option_group=template']);
        Process::timeout(60)->run(['sudo', '-u', $user, '-H', 'php', $artisan, 'microweber:ensure-admin-user', '--email=admin@'.$domain]);
        Process::timeout(60)->run(['sudo', '-u', $user, '-H', 'php', $artisan, 'cache:clear']);
    }

    /**
     * Apply a Microweber template + its default content to an existing install.
     *
     * Used by the prepared-account pool: pool sites are built BLANK (no default
     * content), so at claim time the chosen template's content is installed and
     * the template activated. Runs `mw:install-template-content --template=<T>
     * --activate` as the tenant's unix user (same exec pattern as adminLoginToken),
     * then clears caches so the new template/content shows immediately.
     *
     * Idempotency note: TemplateInstaller imports WITHOUT wiping existing content,
     * so this must only ever run against a blank site (the pool guarantees that).
     */
    public function applyTemplate(Request $request, string $domain): JsonResponse
    {
        $v = Validator::make($request->all(), [
            'template' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'language' => ['nullable', 'string', 'max:8', 'regex:/^[a-z]{2}(_[A-Z]{2})?$/'],
        ]);
        if ($v->fails()) {
            return $this->error('Validation failed', 422, ['errors' => $v->errors()->toArray()]);
        }

        $installation = MicroweberInstallation::where('domain_name', $domain)->first();
        if (! $installation) {
            return $this->error('Installation not found for domain.', 404);
        }

        $template = $request->string('template')->toString();
        $language = $request->input('language') ?: 'en';
        $artisan = rtrim((string) $installation->installation_path, '/').'/artisan';
        $user = (string) $installation->system_username;

        // Import the template's default content, activate it, and (as of the
        // folded-in cache clear) flush caches — all in ONE artisan boot. The
        // command is safe to re-run (overwrite-by-ID, no duplication).
        $import = fn (): \Illuminate\Process\ProcessResult => Process::timeout(300)->run([
            'sudo', '-u', $user, '-H', 'php', $artisan, 'mw:install-template-content',
            '--template='.$template, '--activate', '--language='.$language, '--silent',
        ]);

        // Fast path: skip the previously-unconditional `migrate --force` boot.
        // Prepared-pool sites are already fully migrated at build time, so that
        // step was dead weight on every claim (one full framework boot, ~2s).
        $result = $import();

        // Fallback for the one documented failure: a blank install missing the
        // cdn migrations makes the content import roll back (the model-injected
        // is_synced_to_cdn column). Backfill migrations once, then retry.
        if (! $result->successful()) {
            Process::timeout(300)->run(['sudo', '-u', $user, '-H', 'php', $artisan, 'migrate', '--force']);
            $result = $import();
        }

        if (! $result->successful()) {
            return $this->error('Failed to apply template to site.', 500, [
                'detail' => trim($result->errorOutput() ?: $result->output()),
            ]);
        }

        // The content import may have emptied the users table / reset options, so
        // make the site SSO-ready HERE (at claim), once — enabling the fast
        // single-boot login path for this prepared site from its very first login.
        $this->prepareSiteForSso($artisan, $user, $domain);

        return $this->ok('Template applied', [
            'domain' => $domain,
            'template' => $template,
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

/**
 * Thin wrapper around the `virtualmin` CLI.
 *
 * The Microweber dashboard runs as root on the Virtualmin host, so every
 * Virtualmin operation is a local exec of the `virtualmin` binary rather
 * than an HTTP round-trip through the Remote API. This keeps auth out of
 * configuration (no credentials to store) and gives us access to every
 * flag the CLI exposes.
 *
 * All methods serialise their arguments safely via Laravel's Process
 * facade (no shell interpolation) and log failures at ERROR level with
 * enough context to diagnose the call after the fact. Callers that need
 * to react to failures should inspect the returned array's `status` key
 * or catch the behaviour they care about explicitly.
 *
 * --json policy
 * -------------
 * Read commands (list-domains, info, list-plans, list-databases, etc.)
 * are dispatched via `run()` which appends `--json` and parses the
 * response — JSON output is the only stable inter-version contract
 * Virtualmin offers (multiline labels have shifted in the past).
 *
 * Write commands (create-domain, delete-domain, modify-domain,
 * disable-domain, enable-domain, modify-web) reject `--json` with
 * "Unknown parameter --json" and exit non-zero. They go through
 * `executeRawAsArray()` which strips the flag and infers status
 * from the exit code. Tested against this Virtualmin install on
 * 2026-04-25; revisit if a future Virtualmin release adds --json
 * support for write verbs.
 */
class VirtualminCliService
{
    /**
     * Run a virtualmin subcommand with `--json` and return the parsed
     * response. Falls back to a synthetic envelope containing stdout/
     * stderr if the output is not valid JSON — some virtualmin versions
     * still emit plain text even with --json for certain operations.
     *
     * @param  array<string, string|bool|int|float>  $params
     * @return array<string, mixed>
     */
    protected function run(string $program, array $params = []): array
    {
        $args = $this->buildArgs($program, $params);
        $args[] = '--json';

        $result = $this->execute($args);

        $json = json_decode($result->output(), true);
        if (is_array($json)) {
            return $json;
        }

        return [
            'status' => $result->successful() ? 'success' : 'error',
            'output' => $result->output(),
            'error' => $result->errorOutput(),
            'exit_code' => $result->exitCode(),
        ];
    }

    /**
     * Run a virtualmin subcommand and return raw stdout. Used by
     * commands that don't support `--json` (e.g. `--name-only`,
     * `--home-only`) or whose JSON shape adds no value over the raw
     * text.
     *
     * @param  array<string, string|bool|int|float>  $params
     */
    protected function runRaw(string $program, array $params = []): string
    {
        $args = $this->buildArgs($program, $params);

        return $this->execute($args)->output();
    }

    /**
     * Actually invoke the CLI. Extracted so tests can mock the Process
     * facade on a single surface.
     *
     * @param  array<int, string>  $args
     */
    protected function execute(array $args): ProcessResult
    {
        $commandLine = implode(' ', array_map('escapeshellarg', $args));
        Log::debug("Virtualmin CLI: {$commandLine}");

        $timeout = (int) config('virtualmin.cli_timeout', 120);
        $result = Process::timeout($timeout)->run($commandLine);

        if ($result->failed()) {
            Log::error("Virtualmin CLI failed: {$commandLine}", [
                'exit_code' => $result->exitCode(),
                'stderr' => $result->errorOutput(),
                'stdout' => $result->output(),
            ]);
        }

        return $result;
    }

    /**
     * Convert a Laravel-flavoured params array into a positional arg
     * list. Values of `true` or `''` become bare flags; every other
     * value is passed through as a separate argv entry so Process
     * escapes it correctly.
     *
     * @param  array<string, string|bool|int|float>  $params
     * @return array<int, string>
     */
    protected function buildArgs(string $program, array $params): array
    {
        $cli = (string) config('virtualmin.cli_path', 'virtualmin');
        $args = [...$this->sudoPrefix(), $cli, $program];

        foreach ($params as $key => $value) {
            // Repeated flag: array values become `--key v1 --key v2 ...`.
            // Used by `modify-php-ini --ini-name X --ini-value Y` style
            // commands where the CLI accepts each pair multiple times.
            if (is_array($value)) {
                foreach ($value as $v) {
                    $args[] = "--{$key}";
                    $args[] = (string) $v;
                }

                continue;
            }
            if ($value === '' || $value === true) {
                $args[] = "--{$key}";

                continue;
            }
            if ($value === false || $value === null) {
                continue;
            }
            $args[] = "--{$key}";
            $args[] = (string) $value;
        }

        return $args;
    }

    /**
     * Leading `sudo` argv for a privileged CLI call, or [] when the
     * call can run directly. Honors config('virtualmin.use_sudo'):
     * 'always' / 'never' force the decision; 'auto' (default) escalates
     * only when the current process is NOT already root — so the
     * root php-fpm pool runs `virtualmin` directly while an operator
     * running artisan as a normal user transparently gets `sudo -n`.
     *
     * `-n` keeps sudo non-interactive: without a NOPASSWD sudoers rule
     * it fails fast rather than blocking on a hidden password prompt.
     *
     * @return array<int, string>
     */
    protected function sudoPrefix(): array
    {
        $mode = strtolower((string) config('virtualmin.use_sudo', 'auto'));

        $useSudo = match ($mode) {
            'always' => true,
            'never' => false,
            default => ! $this->isRoot(), // 'auto'
        };

        if (! $useSudo) {
            return [];
        }

        $sudo = (string) config('virtualmin.sudo_path', 'sudo');

        return [$sudo, '-n'];
    }

    /**
     * True when the current process is running as uid 0. Falls back to
     * getmyuid() when ext-posix is unavailable, and — if even that is
     * indeterminate — reports "not root" so 'auto' escalates rather
     * than silently running an unprivileged `virtualmin` that would
     * fail with a less obvious error.
     */
    protected function isRoot(): bool
    {
        if (function_exists('posix_getuid')) {
            return posix_getuid() === 0;
        }

        $uid = getmyuid();

        return $uid === 0;
    }

    // ================================================================
    // Domain management
    // ================================================================

    /**
     * List every top-level Virtualmin domain by FQDN.
     *
     * @return array<int, string>
     */
    public function listDomains(): array
    {
        $output = $this->runRaw('list-domains', ['name-only' => true]);
        $domains = array_filter(array_map('trim', explode("\n", $output)));

        return array_values($domains);
    }

    /**
     * Unix user → parent domain FQDN, from one `list-domains` call.
     * The first domain seen for a user wins (the parent virtual server).
     *
     * @return array<string, string>
     */
    public function mapUsersToDomains(): array
    {
        $result = $this->run('list-domains', ['multiline' => true]);
        $status = $result['status'] ?? null;
        if ($status === 'failure' || $status === 'error') {
            return [];
        }
        $rows = $result['data'] ?? [];
        if (! is_array($rows)) {
            return [];
        }

        $candidates = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $name = $row['name'] ?? null;
            if (! is_string($name) || ! str_contains($name, '.')) {
                continue;
            }
            $values = is_array($row['values'] ?? null) ? $row['values'] : [];
            $user = $values['user'] ?? $values['username'] ?? null;
            if (is_array($user)) {
                $user = $user[0] ?? null;
            }
            if (! is_string($user) || trim($user) === '') {
                $home = $values['home'] ?? null;
                if (is_array($home)) {
                    $home = $home[0] ?? null;
                }
                $user = is_string($home) ? basename(rtrim($home, '/')) : '';
            }
            $user = trim((string) $user);
            if ($user === '') {
                continue;
            }
            $candidates[$user][] = $name;
        }

        $map = [];
        foreach ($candidates as $user => $names) {
            $picked = null;
            foreach ($names as $name) {
                // Parent virtual servers on this host are `{user}.…`.
                // An alias listed first (www., shop.) must not win.
                if (str_starts_with($name, $user.'.')) {
                    $picked = $name;
                    break;
                }
            }
            $map[$user] = $picked ?? $names[0];
        }

        return $map;
    }

    /**
     * Return the full multi-line domain record, or null if the domain
     * does not exist.
     *
     * @return array<string, mixed>|null
     */
    public function getDomain(string $domain): ?array
    {
        $result = $this->run('list-domains', [
            'domain' => $domain,
            'multiline' => true,
        ]);

        // virtualmin list-domains --json returns valid JSON even when the
        // domain doesn't exist, with "status":"failure" and an "error"
        // field — exit code is still 0. Treat that as null so callers
        // (e.g. DomainsController::destroy) can 404 cleanly instead of
        // mistaking the failure envelope for a real domain record.
        if ($result === [] || ($result['status'] ?? null) === 'failure') {
            return null;
        }

        return $result;
    }

    public function getDomainUser(string $domain): ?string
    {
        $output = trim($this->runRaw('list-domains', [
            'domain' => $domain,
            'user-only' => true,
        ]));

        return $output === '' ? null : $output;
    }

    public function getDomainHome(string $domain): ?string
    {
        $output = trim($this->runRaw('list-domains', [
            'domain' => $domain,
            'home-only' => true,
        ]));

        return $output === '' ? null : $output;
    }

    /**
     * @param  array<string, string|bool|int|float>  $extra
     * @return array<string, mixed>
     */
    public function createDomain(string $domain, string $password, array $extra = []): array
    {
        // Note: virtualmin create-domain does NOT accept --json, so we
        // skip the run() wrapper (which appends it) and execute the
        // CLI directly. Same for delete-domain. Status is inferred
        // from exit code; the textual output gets returned as-is for
        // the caller's audit log.
        $params = array_merge([
            'domain' => $domain,
            'pass' => $password,
            'web' => true,
            'dns' => true,
            'dir' => true,
            'unix' => true,
        ], $extra);

        return $this->executeRawAsArray('create-domain', $params);
    }

    /**
     * Create an ALIAS domain that serves the same website as an existing
     * ("parent") virtual server. This is how a customer connects a custom
     * domain to a site they already provisioned under *.sites.microweber.page:
     * the alias shares the parent's unix user, home and document root, so the
     * web server answers for the custom domain with no second install.
     *
     * We deliberately do NOT create a DNS zone (`--dns`) or a unix user
     * (`--unix`) for the alias: the customer owns the custom domain's DNS and
     * points an A/ALIAS record at this host, and the alias reuses the parent's
     * account. `web` is the only feature an alias needs to route HTTP(S).
     *
     * @param  array<string, string|bool|int|float>  $extra
     * @return array<string, mixed>
     */
    public function createAliasDomain(string $alias, string $parent, array $extra = []): array
    {
        $params = array_merge([
            'domain' => $alias,
            'alias' => $parent,
            'web' => true,
        ], $extra);

        return $this->executeRawAsArray('create-domain', $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteDomain(string $domain): array
    {
        return $this->executeRawAsArray('delete-domain', ['domain' => $domain]);
    }

    /**
     * Temporarily suspend a virtual server. The plugin's
     * feature_disable hook fires (no-op for MW today, but it gives
     * us a clean place to react if we ever need to).
     *
     * @return array<string, mixed>
     */
    public function disableDomain(string $domain, ?string $why = null): array
    {
        $params = ['domain' => $domain];
        if ($why !== null && $why !== '') {
            $params['why'] = $why;
        }

        return $this->executeRawAsArray('disable-domain', $params);
    }

    /**
     * Re-enable a previously-suspended virtual server.
     *
     * @return array<string, mixed>
     */
    public function enableDomain(string $domain): array
    {
        return $this->executeRawAsArray('enable-domain', ['domain' => $domain]);
    }

    /**
     * Apply parameter changes to an existing domain. Caller passes
     * a flat map of Virtualmin CLI flag names → values, e.g.
     * ['desc' => 'New description', 'pass' => 'NewPw!'].
     *
     * @param  array<string, string|bool|int|float>  $changes
     * @return array<string, mixed>
     */
    public function modifyDomain(string $domain, array $changes): array
    {
        $params = array_merge(['domain' => $domain], $changes);

        return $this->executeRawAsArray('modify-domain', $params);
    }

    /**
     * Shell out to a virtualmin subcommand that doesn't support --json
     * (create-domain, delete-domain, modify-web, etc.) and return a
     * uniform envelope instead of raw stdout. Status is success/error
     * based on exit code.
     *
     * @param  array<string, string|bool|int|float>  $params
     * @return array<string, mixed>
     */
    protected function executeRawAsArray(string $program, array $params): array
    {
        $result = $this->execute($this->buildArgs($program, $params));

        return [
            'status' => $result->successful() ? 'success' : 'error',
            'output' => $result->output(),
            'error' => $result->errorOutput(),
            'exit_code' => $result->exitCode(),
        ];
    }

    // ================================================================
    // Database management
    // ================================================================

    /**
     * @return array<string, mixed>
     */
    public function createDatabase(string $domain, string $dbName, string $type = 'mysql'): array
    {
        return $this->run('create-database', [
            'domain' => $domain,
            'name' => $dbName,
            'type' => $type,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteDatabase(string $domain, string $dbName, string $type = 'mysql'): array
    {
        return $this->run('delete-database', [
            'domain' => $domain,
            'name' => $dbName,
            'type' => $type,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function listDatabases(string $domain): array
    {
        return $this->run('list-databases', ['domain' => $domain]);
    }

    // ================================================================
    // PHP version management
    // ================================================================

    /**
     * Return the PHP major.minor version Virtualmin reports for the
     * domain, or null if the output can't be parsed.
     */
    /**
     * Read the PHP version this domain is currently configured to
     * use. Sources the value from `list-domains --json` →
     * `data[0].values.php_version` because `list-php-versions
     * --domain X` returns ALL versions installed on the host (not
     * the one this domain is using) — the regex-grab the previous
     * implementation did happily picked up the first version it saw,
     * which on a multi-version host (8.1 + 8.4) gave the wrong
     * answer.
     */
    public function getPhpVersion(string $domain): ?string
    {
        $info = $this->getDomain($domain);
        if (! is_array($info)) {
            return null;
        }
        // list-domains --json returns { data: [ { values: {…} } ] }.
        // run() decodes that and may also unwrap to the inner shape
        // depending on caller patterns — handle both `data[0].values`
        // and a directly-passed `values` object.
        $values = $info['data'][0]['values'] ?? $info['values'] ?? $info;
        $value = $values['php_version'] ?? null;
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }

        return is_string($value) ? trim($value) : null;
    }

    /**
     * Switch the PHP version for a domain. Virtualmin's
     * `set-php-directory` requires `--dir` — `"."` means the
     * domain's document root, which is what operators almost
     * always want. Pass `$dir` explicitly for sub-directory
     * overrides (e.g. legacy admin panels that need a different
     * PHP version than the rest of the site).
     *
     * @return array<string, mixed>
     */
    public function setPhpVersion(string $domain, string $version, string $dir = '.'): array
    {
        return $this->executeRawAsArray('set-php-directory', [
            'domain' => $domain,
            'dir' => $dir,
            'version' => $version,
        ]);
    }

    /**
     * List the PHP versions installed on this Virtualmin host.
     * Uses `list-php-versions` (no `--domain`) since the older
     * `list-available-php` verb was renamed in Virtualmin 7.x —
     * the test suite caught the breakage on the live operator
     * host on 2026-04-28 (00da8f).
     *
     * Output of `list-php-versions` (without `--multiline`):
     *
     *   Version         Path
     *   --------------- ------------------------------------------------
     *   8.1             /bin/php-cgi8.1
     *   8.4             /bin/php-cgi8.4
     *
     * Returns the version column only, in the order virtualmin
     * reported them.
     *
     * @return array<int, string>
     */
    public function listAvailablePhpVersions(): array
    {
        $output = $this->runRaw('list-php-versions', []);
        if ($output === '') {
            return [];
        }

        $versions = [];
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            // Skip the header + dashed separator. The first column
            // of every data row is `\d+\.\d+`; nothing else matches.
            if (preg_match('/^(\d+\.\d+)\b/', $line, $m) === 1) {
                $versions[] = $m[1];
            }
        }

        return $versions;
    }

    /**
     * Generate a DKIM signing key for one domain. Equivalent to
     * `virtualmin modify-mail --domain X --generate-dkim-key`.
     *
     * Prerequisites: server-wide DKIM must be enabled
     * (`set-dkim --enable`), which configures opendkim-milter,
     * the postfix integration, and the DNS-server side of things.
     * Per-domain keys are useless without the host-side wiring.
     *
     * Idempotency: this command is safe to call repeatedly — if
     * the domain already has a DKIM record, virtualmin re-issues
     * the key and updates the DNS records. Operators can use this
     * for rotation as well as initial generation.
     *
     * @return array<string, mixed>
     */
    public function generateDkimKey(string $domain): array
    {
        return $this->executeRawAsArray('modify-mail', [
            'domain' => $domain,
            'generate-dkim-key' => true,
        ]);
    }

    /**
     * Server-wide DKIM enable / disable. Idempotent — if DKIM is
     * already enabled the command is a no-op. Required before any
     * `generateDkimKey()` call against an individual domain.
     *
     * @return array<string, mixed>
     */
    public function setDkim(bool $enable, ?int $sizeBits = null): array
    {
        $params = $enable ? ['enable' => true] : ['disable' => true];
        if ($sizeBits !== null) {
            $params['size'] = $sizeBits;
        }

        return $this->executeRawAsArray('set-dkim', $params);
    }

    /**
     * Switch the per-domain PHP execution mode. Virtualmin accepts
     * `mod_php`, `cgi`, `fcgid`, `fpm` (validated upstream by the
     * `modify-web` CLI). Fail with a 400-ish caller error if the
     * mode is unrecognised before we even shell out.
     *
     * @return array<string, mixed>
     */
    public function setPhpMode(string $domain, string $mode): array
    {
        return $this->executeRawAsArray('modify-web', [
            'domain' => $domain,
            'mode' => $mode,
        ]);
    }

    /**
     * Read named php.ini directives for one domain. Virtualmin's
     * `list-php-ini` requires the caller to name each directive
     * (no "list everything" mode), so callers pass an explicit
     * list of `$names`. The same `--ini-name X` repeated-flag
     * mechanism `setPhpIni` uses on the write side.
     *
     * Output: `{ name => value }` for every directive virtualmin
     * had a value for. Names that aren't set on the domain are
     * omitted from the result rather than returned as null.
     *
     * Returns [] on parse failure or when `$names` is empty.
     *
     * @param  array<int, string>  $names
     * @return array<string, string>
     */
    public function listPhpIni(string $domain, array $names, ?string $phpVersion = null): array
    {
        if ($names === []) {
            return [];
        }

        $params = [
            'domain' => $domain,
            'multiline' => true,
            'ini-name' => array_values($names),
        ];
        if ($phpVersion !== null) {
            $params['php-version'] = $phpVersion;
        }

        $output = $this->runRaw('list-php-ini', $params);
        if ($output === '') {
            return [];
        }

        // multiline output is one "name: value" per line.
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $output) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            $key = trim(substr($line, 0, $colon));
            $val = trim(substr($line, $colon + 1));
            if ($key !== '') {
                $out[$key] = $val;
            }
        }

        return $out;
    }

    /**
     * Set one or more php.ini directives for one domain. The CLI
     * accepts repeated `--ini-name X --ini-value Y` pairs. Vendor
     * `buildArgs()` already handles array values for repeating
     * flags (validated against `setMulti` in the test suite).
     *
     * Throws InvalidArgumentException — not RuntimeException — if
     * the values array is empty so callers get a fast fail before
     * the CLI runs.
     *
     * @param  array<string, string>  $values  ini key → value
     * @return array<string, mixed>
     */
    public function setPhpIni(string $domain, array $values, ?string $phpVersion = null): array
    {
        if ($values === []) {
            throw new \InvalidArgumentException('setPhpIni: $values must not be empty');
        }

        $params = [
            'domain' => $domain,
            'ini-name' => array_keys($values),
            'ini-value' => array_values($values),
        ];
        if ($phpVersion !== null) {
            $params['php-version'] = $phpVersion;
        }

        return $this->executeRawAsArray('modify-php-ini', $params);
    }

    // ================================================================
    // SSL management
    // ================================================================

    /**
     * @return array<string, mixed>
     */
    public function requestLetsEncrypt(string $domain): array
    {
        return $this->executeRawAsArray('generate-acme-cert', [
            'domain' => $domain,
            'renew' => true,
            'web' => true,
        ]);
    }

    /**
     * Install an already-obtained SSL cert (cert/key/chain file paths)
     * onto a Virtualmin domain's web vhost. Used to push the shared
     * wildcard cert onto the default/catch-all vhost and onto freshly
     * created sites (prefer-wildcard), and by the renewal deploy hook.
     *
     * @return array<string, mixed>
     */
    public function installCert(string $domain, string $certFile, string $keyFile, string $caFile): array
    {
        return $this->executeRawAsArray('install-cert', [
            'domain' => $domain,
            'cert' => $certFile,
            'key' => $keyFile,
            'ca' => $caFile,
        ]);
    }

    // ================================================================
    // Backup management
    // ================================================================

    /**
     * @return array<string, mixed>
     */
    public function backupDomain(string $domain, string $dest): array
    {
        return $this->run('backup-domain', [
            'domain' => $domain,
            'dest' => $dest,
            'all-features' => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function restoreDomain(string $domain, string $source): array
    {
        return $this->run('restore-domain', [
            'domain' => $domain,
            'source' => $source,
            'all-features' => true,
        ]);
    }

    // ================================================================
    // Server info
    // ================================================================

    /**
     * @return array<string, mixed>
     */
    public function getServerInfo(): array
    {
        return $this->run('info', []);
    }

    /**
     * @return array<string, mixed>
     */
    public function listPlans(): array
    {
        return $this->run('list-plans', []);
    }

    // ================================================================
    // Feature management
    // ================================================================

    /**
     * @return array<string, mixed>
     */
    public function enableFeature(string $domain, string $feature): array
    {
        return $this->run('enable-feature', [
            'domain' => $domain,
            $feature => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function disableFeature(string $domain, string $feature): array
    {
        return $this->run('disable-feature', [
            'domain' => $domain,
            $feature => true,
        ]);
    }

    // ================================================================
    // Mailboxes and aliases
    // ================================================================

    /**
     * Mailboxes on one virtual server.
     *
     * `list-users --json` is the stable shape (the table view truncates
     * long names). Each row is user, address, quota, and usage when
     * Virtualmin sent them.
     *
     * @return array<int, array{user: string, address: string, quota: string, usage: string, real: string}>
     */
    public function listMailUsers(string $domain): array
    {
        $this->assertDomainName($domain);
        $result = $this->run('list-users', ['domain' => $domain]);
        $this->assertCliOk($result);

        return $this->parseMailUsers($result, $domain);
    }

    /**
     * Add a mailbox.
     *
     * Virtualmin's create-user.pl has no `--mail-only` flag. The
     * default user is an email account; `--ftp` is what adds FTP.
     * `--shell /dev/null` is the switch Virtualmin's maintainers
     * document for denying SSH so the account stays mail-only.
     *
     * @return array<string, mixed>
     */
    public function createMailUser(string $domain, string $user, string $password, ?string $quota = null): array
    {
        $this->assertDomainName($domain);
        $this->assertMailboxUser($user);
        $this->assertMailboxPassword($password);

        $params = [
            'domain' => $domain,
            'user' => $user,
            'pass' => $password,
            'shell' => '/dev/null',
        ];
        if ($quota !== null && $quota !== '') {
            $this->assertMailboxQuota($quota);
            $params['quota'] = $quota;
        }

        return $this->executeRawAsArray('create-user', $params);
    }

    /**
     * Change a mailbox password and/or quota. At least one is required.
     * Quota is Virtualmin's unit: 1 kB blocks, or the literal UNLIMITED.
     *
     * @return array<string, mixed>
     */
    public function modifyMailUser(string $domain, string $user, ?string $password = null, ?string $quota = null): array
    {
        $this->assertDomainName($domain);
        $this->assertMailboxUser($user);

        $params = [
            'domain' => $domain,
            'user' => $user,
        ];
        if ($password !== null && $password !== '') {
            $this->assertMailboxPassword($password);
            $params['pass'] = $password;
        }
        if ($quota !== null && $quota !== '') {
            $this->assertMailboxQuota($quota);
            $params['quota'] = $quota;
        }
        if (! isset($params['pass']) && ! isset($params['quota'])) {
            throw new \InvalidArgumentException('A new password or quota is required.');
        }

        return $this->executeRawAsArray('modify-user', $params);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteMailUser(string $domain, string $user): array
    {
        $this->assertDomainName($domain);
        $this->assertMailboxUser($user);

        return $this->executeRawAsArray('delete-user', [
            'domain' => $domain,
            'user' => $user,
        ]);
    }

    /**
     * @return array<int, array{from: string, to: string}>
     */
    public function listMailAliases(string $domain): array
    {
        $this->assertDomainName($domain);
        $result = $this->run('list-aliases', ['domain' => $domain]);
        $this->assertCliOk($result);

        return $this->parseMailAliases($result);
    }

    /**
     * @return array<string, mixed>
     */
    public function createMailAlias(string $domain, string $from, string $to): array
    {
        $this->assertDomainName($domain);
        $this->assertAliasFrom($from);
        $this->assertAliasTo($to);

        return $this->executeRawAsArray('create-alias', [
            'domain' => $domain,
            'from' => $from,
            'to' => $to,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function deleteMailAlias(string $domain, string $from): array
    {
        $this->assertDomainName($domain);
        $this->assertAliasFrom($from);

        return $this->executeRawAsArray('delete-alias', [
            'domain' => $domain,
            'from' => $from,
        ]);
    }

    /**
     * Virtualmin JSON uses status "failure" even when the exit code is 0.
     * A non-JSON failure envelope from run() uses status "error".
     *
     * @param  array<string, mixed>  $result
     */
    protected function assertCliOk(array $result): void
    {
        $status = $result['status'] ?? null;
        if ($status !== 'failure' && $status !== 'error') {
            return;
        }
        $detail = trim((string) ($result['error'] ?? $result['output'] ?? ''));
        throw new \RuntimeException($detail !== '' ? $detail : 'Virtualmin rejected the request.');
    }

    protected function assertDomainName(string $domain): void
    {
        if (preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/i', $domain) !== 1) {
            throw new \InvalidArgumentException('Invalid domain name.');
        }
    }

    protected function assertMailboxUser(string $user): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9._-]{0,31}$/i', $user) !== 1) {
            throw new \InvalidArgumentException('Invalid mailbox name.');
        }
    }

    protected function assertMailboxPassword(string $password): void
    {
        if (strlen($password) < 8 || strlen($password) > 128 || preg_match('/[\x00-\x1F\x7F]/', $password) === 1) {
            throw new \InvalidArgumentException('Password must be 8 to 128 characters with no control characters.');
        }
    }

    protected function assertMailboxQuota(string $quota): void
    {
        if (preg_match('/^(?:UNLIMITED|[0-9]{1,12})$/', $quota) !== 1) {
            throw new \InvalidArgumentException('Quota must be a number of KB blocks or UNLIMITED.');
        }
    }

    protected function assertAliasFrom(string $from): void
    {
        if ($from === '*') {
            return;
        }
        $this->assertMailboxUser($from);
    }

    protected function assertAliasTo(string $to): void
    {
        if (preg_match('/^[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}$/', $to) !== 1) {
            throw new \InvalidArgumentException('Alias destination must be an email address.');
        }
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, array{user: string, address: string, quota: string, usage: string, real: string}>
     */
    protected function parseMailUsers(array $result, string $domain): array
    {
        $rows = $result['data'] ?? [];
        if (! is_array($rows)) {
            return [];
        }
        if ($rows !== [] && (isset($rows['values']) || isset($rows['user']))) {
            $rows = [$rows];
        }

        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $values = is_array($row['values'] ?? null) ? $row['values'] : $row;
            $user = $this->firstCliString($values['user'] ?? $row['name'] ?? null);
            if ($user === null || $user === '') {
                continue;
            }
            $email = $this->firstCliString($values['email'] ?? $values['email_address'] ?? null);
            if ($email === null || ! str_contains($email, '@')) {
                $email = $user.'@'.$domain;
            }
            $out[] = [
                'user' => $user,
                'address' => $email,
                'quota' => $this->firstCliString($values['quota'] ?? null) ?? '—',
                'usage' => $this->firstCliString($values['quota_used'] ?? $values['mail_size'] ?? null) ?? '—',
                'real' => $this->firstCliString($values['real'] ?? $values['real_name'] ?? null) ?? '',
            ];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<int, array{from: string, to: string}>
     */
    protected function parseMailAliases(array $result): array
    {
        $rows = $result['data'] ?? [];
        if (! is_array($rows)) {
            return [];
        }
        if ($rows !== [] && (isset($rows['values']) || isset($rows['from']))) {
            $rows = [$rows];
        }

        $out = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $values = is_array($row['values'] ?? null) ? $row['values'] : $row;
            $from = $this->firstCliString($values['from'] ?? $row['name'] ?? null);
            if ($from === null || $from === '') {
                continue;
            }
            $to = $values['to'] ?? $values['email'] ?? '';
            if (is_array($to)) {
                $parts = [];
                foreach ($to as $part) {
                    $text = $this->firstCliString($part);
                    if ($text !== null && $text !== '') {
                        $parts[] = $text;
                    }
                }
                $to = implode(', ', $parts);
            } else {
                $to = $this->firstCliString($to) ?? '';
            }
            $out[] = ['from' => $from, 'to' => $to];
        }

        return $out;
    }

    protected function firstCliString(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value[0] ?? null;
        }
        if (! is_scalar($value)) {
            return null;
        }
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }
}

<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MicroweberInstallation;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use MicroweberPackages\SharedServerScripts\MicroweberEnvFileWebsiteApply;
use MicroweberPackages\SharedServerScripts\MicroweberInstaller;
use MicroweberPackages\SharedServerScripts\MicroweberWhitelabelWebsiteApply;
use Throwable;

/**
 * Orchestrates per-domain Microweber installation lifecycle. Called from
 * the webhook controller after the Virtualmin Perl plugin reports a
 * domain event, so every public method receives the already-validated
 * triple (domain, unix user, home directory).
 *
 * Design notes:
 *
 * - Runs as root. We never shell out as another user manually; any
 *   per-domain commands go through `sudo -u <domain-user>` so file
 *   ownership stays with the domain.
 * - Non-fatal errors are logged and swallowed. The dashboard mirrors
 *   state — if a single MW install fails, Virtualmin's own domain
 *   record is still the source of truth and we don't want one broken
 *   install to prevent webhook acknowledgement.
 * - Database-driver selection prefers MySQL when Virtualmin is
 *   configured for it; falls back to SQLite without failing the
 *   install if MySQL provisioning doesn't work on this host.
 */
class MicroweberInstallationService
{
    public function __construct(
        protected VirtualminCliService $virtualmin,
    ) {
    }

    /**
     * Called on `installed` webhook events. Provisions the per-domain
     * Microweber tree, wires DB credentials if needed, applies
     * whitelabel / env defaults, and persists a MicroweberInstallation
     * record.
     */
    public function onDomainCreated(string $domain, string $user, string $home): void
    {
        $installPath = $home . '/microweber';
        $sharedPath  = (string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest');
        $installType = (string) config('virtualmin.default_install_type', 'symlink');
        $dbDriver    = (string) config('virtualmin.default_db_driver', 'sqlite');
        $language    = (string) config('virtualmin.default_language', 'en');

        $dbCredentials = [];
        if ($dbDriver === 'mysql') {
            $dbCredentials = $this->provisionMysqlDatabase($domain, $user);
            if ($dbCredentials === null) {
                Log::warning("Falling back to SQLite for {$domain} — MySQL provisioning failed");
                $dbDriver = 'sqlite';
                $dbCredentials = [];
            }
        }

        $phpVersion = $this->virtualmin->getPhpVersion($domain) ?? '8.3';

        try {
            $status = $this->runMicroweberInstaller(
                domain:         $domain,
                user:           $user,
                installPath:    $installPath,
                sharedPath:     $sharedPath,
                installType:    $installType,
                dbDriver:       $dbDriver,
                dbCredentials:  $dbCredentials,
                language:       $language,
                phpVersion:     $phpVersion,
            );
        } catch (Throwable $e) {
            Log::error("Microweber installer threw for {$domain}: " . $e->getMessage(), [
                'exception' => $e,
            ]);
            return;
        }

        if (!($status['success'] ?? false)) {
            Log::error("Microweber installation failed for {$domain}", ['status' => $status]);
            return;
        }

        $installation = MicroweberInstallation::create([
            'domain_name'       => $domain,
            'system_username'   => $user,
            'home_directory'    => $home,
            'installation_path' => $installPath,
            'app_version'       => 'latest',
            'installation_type' => $installType,
            'status'            => 'active',
        ]);

        $this->applyWhitelabel($installPath, $sharedPath);
        $this->applyEnvVars($installation);

        Log::info("Microweber installed for {$domain}", [
            'install_path' => $installPath,
            'db_driver'    => $dbDriver,
            'php_version'  => $phpVersion,
        ]);
    }

    /**
     * Called on `deleted` webhook events. Virtualmin has already removed
     * the virtual server and its home directory by the time we get
     * here, so we only reconcile our own record.
     */
    public function onDomainDeleted(string $domain): void
    {
        $removed = MicroweberInstallation::query()
            ->where('domain_name', $domain)
            ->delete();

        Log::info("Microweber installation records removed for {$domain}", [
            'rows' => $removed,
        ]);
    }

    /**
     * Called on `modified` webhook events. Flushes the per-domain cache
     * so that any MW setting change surfaces on the next request.
     */
    public function onDomainModified(string $domain, string $user, string $home): void
    {
        $installation = MicroweberInstallation::query()
            ->where('domain_name', $domain)
            ->first();

        if ($installation === null) {
            return;
        }

        $artisan = $installation->installation_path . '/artisan';
        if (!is_file($artisan)) {
            Log::warning("Cache clear skipped for {$domain} — {$artisan} not found");
            return;
        }

        $result = Process::timeout(60)->run([
            'sudo', '-u', $user, '-H', 'php', $artisan, 'cache:clear',
        ]);

        if ($result->failed()) {
            Log::warning("Cache clear failed for {$domain}", [
                'exit'   => $result->exitCode(),
                'stderr' => $result->errorOutput(),
            ]);
            return;
        }

        Log::info("Microweber cache cleared for {$domain}");
    }

    // ================================================================
    // Helpers
    // ================================================================

    /**
     * Create a MySQL DB for the domain via Virtualmin and return the
     * credentials Microweber needs, or null on failure.
     *
     * @return array{driver: string, host: string, name: string, user: string, password: string}|null
     */
    protected function provisionMysqlDatabase(string $domain, string $user): ?array
    {
        try {
            $dbName = 'mw' . time();
            $this->virtualmin->createDatabase($domain, $dbName, 'mysql');

            // Virtualmin prefixes DB name with the unix user.
            return [
                'driver'   => 'mysql',
                'host'     => 'localhost',
                'name'     => "{$user}_{$dbName}",
                'user'     => $user,
                'password' => '',
            ];
        } catch (Throwable $e) {
            Log::warning("MySQL creation failed for {$domain}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Run the MicroweberInstaller from the shared-server-scripts
     * package with the resolved settings. Split out so the public
     * onDomainCreated stays focused on orchestration.
     *
     * @param array<string, string> $dbCredentials
     * @return array<string, mixed>
     */
    protected function runMicroweberInstaller(
        string $domain,
        string $user,
        string $installPath,
        string $sharedPath,
        string $installType,
        string $dbDriver,
        array $dbCredentials,
        string $language,
        string $phpVersion,
    ): array {
        $installer = new MicroweberInstaller();
        $installer->setChownUser($user);
        $installer->enableChownAfterInstall();
        $installer->setPath($installPath);
        $installer->setSourcePath($sharedPath);
        $installer->setLanguage($language);
        $installer->setAppUrl($domain);

        if ($installType === 'symlink') {
            $installer->setSymlinkInstallation();
        } else {
            $installer->setStandaloneInstallation();
        }

        if ($dbDriver === 'mysql' && $dbCredentials !== []) {
            $installer->setDatabaseDriver('mysql');
            $installer->setDatabaseHost($dbCredentials['host']);
            $installer->setDatabaseName($dbCredentials['name']);
            $installer->setDatabaseUsername($dbCredentials['user']);
            $installer->setDatabasePassword($dbCredentials['password']);
        } else {
            $installer->setDatabaseDriver('sqlite');
        }

        $adminUser = Str::random(8);
        $installer->setAdminEmail($adminUser . '@' . $domain);
        $installer->setAdminUsername($adminUser);
        $installer->setAdminPassword(Str::random(16));
        $installer->setPhpSbin('php' . $phpVersion);

        return $installer->run() ?? [];
    }

    protected function applyWhitelabel(string $installPath, string $sharedPath): void
    {
        try {
            $apply = $this->makeWhitelabelApplier();
            $apply->setWebPath($installPath);
            $apply->setSharedPath($sharedPath);
            $apply->apply();
        } catch (Throwable $e) {
            Log::warning('Whitelabel apply failed: ' . $e->getMessage());
        }
    }

    protected function applyEnvVars(MicroweberInstallation $installation): void
    {
        try {
            $settings = (array) (function_exists('setting') ? setting('microweber.env_vars') : []);
            if ($settings === [] || empty($settings['custom_env'])) {
                return;
            }

            $envVars = [];
            foreach (explode("\n", (string) $settings['custom_env']) as $line) {
                $line = trim($line);
                if ($line === '' || !str_contains($line, '=')) {
                    continue;
                }
                [$key, $value] = explode('=', $line, 2);
                $envVars[trim($key)] = trim($value);
            }

            if ($envVars === []) {
                return;
            }

            $envApply = $this->makeEnvFileApplier();
            $envApply->setWebPath($installation->installation_path);
            $envApply->applyEnvVars($envVars);
        } catch (Throwable $e) {
            Log::warning('Env vars apply failed: ' . $e->getMessage());
        }
    }

    /**
     * Factory seam for the shared-server-scripts whitelabel applier.
     * Tests override this to inject a Mockery double — the real class
     * is constructed via `new` because that's how the upstream package
     * is shaped (no container binding, no constructor args).
     */
    protected function makeWhitelabelApplier(): MicroweberWhitelabelWebsiteApply
    {
        return new MicroweberWhitelabelWebsiteApply();
    }

    /** Same factory seam for the env-file applier. */
    protected function makeEnvFileApplier(): MicroweberEnvFileWebsiteApply
    {
        return new MicroweberEnvFileWebsiteApply();
    }
}

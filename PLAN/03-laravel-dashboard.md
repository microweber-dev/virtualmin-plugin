# 03 — Laravel Dashboard: Virtualmin API Integration

> **Purpose**: Replace all PhyrePanel infrastructure calls with Virtualmin Remote API calls while keeping the Microweber-specific management logic.

---

## Architecture Change Summary

```
BEFORE (PhyrePanel):
  Laravel App → ShellApi / Direct shell_exec() → Linux commands
  Laravel App → Eloquent Models (Domain, HostingSubscription, etc.) → SQLite/MySQL

AFTER (Virtualmin):
  Laravel App → VirtualminApiService → Virtualmin Remote API (port 10000)
  Laravel App → Eloquent Models (MicroweberInstallation only) → SQLite/MySQL
  Virtualmin Plugin → Webhooks → Laravel App API endpoints
```

---

## New Dependencies to Install

```bash
# Option A: Use fintech-systems package (recommended)
composer require fintech-systems/virtualmin-api

# Option B: Use raw Guzzle (already in Laravel)
# No additional package needed — use Http facade
```

---

## New Service: `VirtualminApiService`

### File: `app/Services/VirtualminApiService.php`

```php
<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class VirtualminApiService
{
    protected string $host;
    protected string $username;
    protected string $password;
    protected bool $verifySsl;

    public function __construct()
    {
        $this->host = config('virtualmin.host', 'https://localhost:10000');
        $this->username = config('virtualmin.username', 'root');
        $this->password = config('virtualmin.password', '');
        $this->verifySsl = config('virtualmin.verify_ssl', false);
    }

    /**
     * Call Virtualmin Remote API
     */
    protected function call(string $program, array $params = []): array
    {
        $params['program'] = $program;
        $params['json'] = 1;

        $response = Http::withBasicAuth($this->username, $this->password)
            ->withOptions(['verify' => $this->verifySsl])
            ->get("{$this->host}/virtual-server/remote.cgi", $params);

        if ($response->failed()) {
            Log::error("Virtualmin API call failed: $program", [
                'status' => $response->status(),
                'body' => $response->body()
            ]);
            throw new \Exception("Virtualmin API call failed: {$response->status()}");
        }

        return $response->json();
    }

    // ============================================================
    // Domain Management
    // ============================================================

    public function listDomains(): array
    {
        return $this->call('list-domains', [
            'name-only' => '',
        ]);
    }

    public function getDomain(string $domain): ?array
    {
        $result = $this->call('list-domains', [
            'domain' => $domain,
            'multiline' => '',
        ]);
        return $result['data'][0] ?? null;
    }

    public function createDomain(array $params): array
    {
        return $this->call('create-domain', $params);
    }

    public function deleteDomain(string $domain): array
    {
        return $this->call('delete-domain', [
            'domain' => $domain,
        ]);
    }

    // ============================================================
    // Database Management (replaces App\Models\Database)
    // ============================================================

    public function createDatabase(string $domain, string $dbName, string $type = 'mysql'): array
    {
        return $this->call('create-database', [
            'domain' => $domain,
            'name' => $dbName,
            'type' => $type,
        ]);
    }

    public function deleteDatabase(string $domain, string $dbName, string $type = 'mysql'): array
    {
        return $this->call('delete-database', [
            'domain' => $domain,
            'name' => $dbName,
            'type' => $type,
        ]);
    }

    public function listDatabases(string $domain): array
    {
        return $this->call('list-databases', [
            'domain' => $domain,
        ]);
    }

    // ============================================================
    // User Management (replaces CreateLinuxWebUser)
    // ============================================================

    public function getDomainUser(string $domain): ?string
    {
        $d = $this->getDomain($domain);
        return $d['values']['username'][0] ?? null;
    }

    public function getDomainHome(string $domain): ?string
    {
        $d = $this->getDomain($domain);
        return $d['values']['home_directory'][0] ?? null;
    }

    // ============================================================
    // PHP Version Management
    // ============================================================

    public function getPhpVersion(string $domain): ?string
    {
        $result = $this->call('list-php-versions', [
            'domain' => $domain,
        ]);
        return $result['data'][0]['values']['version'][0] ?? null;
    }

    public function setPhpVersion(string $domain, string $version): array
    {
        return $this->call('set-php-directory', [
            'domain' => $domain,
            'version' => $version,
        ]);
    }

    // ============================================================
    // SSL Management (replaces SSLManager module)
    // ============================================================

    public function requestLetsEncrypt(string $domain): array
    {
        return $this->call('generate-letsencrypt-cert', [
            'domain' => $domain,
            'renew' => 2,  // auto-renew in 2 months
        ]);
    }

    // ============================================================
    // Backup Management
    // ============================================================

    public function backupDomain(string $domain, string $dest): array
    {
        return $this->call('backup-domain', [
            'domain' => $domain,
            'dest' => $dest,
            'all-features' => '',
        ]);
    }

    public function restoreDomain(string $domain, string $source): array
    {
        return $this->call('restore-domain', [
            'domain' => $domain,
            'source' => $source,
            'all-features' => '',
        ]);
    }
}
```

---

## New Config: `config/virtualmin.php`

```php
<?php

return [
    'host' => env('VIRTUALMIN_HOST', 'https://localhost:10000'),
    'username' => env('VIRTUALMIN_USER', 'root'),
    'password' => env('VIRTUALMIN_PASS', ''),
    'verify_ssl' => env('VIRTUALMIN_VERIFY_SSL', false),

    // Dashboard URL (used by Virtualmin plugin for links)
    'dashboard_url' => env('VIRTUALMIN_DASHBOARD_URL', 'https://localhost:8443'),
];
```

---

## `.env` Additions

```env
VIRTUALMIN_HOST=https://your-server:10000
VIRTUALMIN_USER=root
VIRTUALMIN_PASS=your_secure_password
VIRTUALMIN_VERIFY_SSL=false
VIRTUALMIN_DASHBOARD_URL=https://control.yourdomain.com
```

---

## New: Webhook Controller

The Virtualmin plugin sends webhook notifications when domains are created/deleted/modified:

### File: `app/Http/Controllers/VirtualminWebhookController.php`

```php
<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use App\Services\MicroweberInstallationService;

class VirtualminWebhookController extends Controller
{
    public function handle(Request $request, MicroweberInstallationService $service)
    {
        $event = $request->input('event');
        $domain = $request->input('domain');
        $user = $request->input('user');
        $home = $request->input('home');

        Log::info("Virtualmin webhook: $event for $domain");

        match ($event) {
            'installed' => $service->onDomainCreated($domain, $user, $home),
            'deleted' => $service->onDomainDeleted($domain),
            'modified' => $service->onDomainModified($domain, $user, $home),
            default => Log::warning("Unknown webhook event: $event"),
        };

        return response()->json(['status' => 'ok']);
    }
}
```

### Route: `routes/api.php`

```php
Route::post('/virtualmin/webhook', [VirtualminWebhookController::class, 'handle'])
    ->middleware('api.key');  // Simple API key auth
```

---

## New: `MicroweberInstallationService`

Replaces the logic from `DomainIsCreatedListener`:

### File: `app/Services/MicroweberInstallationService.php`

```php
<?php

namespace App\Services;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Modules\Microweber\App\Models\MicroweberInstallation;

class MicroweberInstallationService
{
    protected VirtualminApiService $virtualmin;

    public function __construct(VirtualminApiService $virtualmin)
    {
        $this->virtualmin = $virtualmin;
    }

    public function onDomainCreated(string $domain, string $user, string $home): void
    {
        $installPath = "$home/microweber";
        $publicHtml = "$home/public_html";
        $settings = $this->getSettings();

        // Determine database driver
        $dbDriver = $settings['database_driver'] ?? 'sqlite';
        $dbCredentials = [];

        if ($dbDriver === 'mysql') {
            try {
                $dbName = 'mw' . time();
                $this->virtualmin->createDatabase($domain, $dbName, 'mysql');
                $dbCredentials = [
                    'driver' => 'mysql',
                    'host' => 'localhost',
                    'name' => $dbName,
                    'user' => $user,
                    'password' => '', // Virtualmin sets domain user's MySQL password
                ];
            } catch (\Exception $e) {
                Log::warning("MySQL creation failed for $domain, falling back to SQLite");
                $dbDriver = 'sqlite';
            }
        }

        // Use shared-server-scripts MicroweberInstaller
        $installer = new \MicroweberPackages\SharedServerScripts\MicroweberInstaller();
        $installer->setChownUser($user);
        $installer->enableChownAfterInstall();
        $installer->setPath($installPath);
        $installer->setSourcePath(config('microweber.sharedPaths.app'));
        $installer->setLanguage($settings['default_installation_language'] ?? 'en');
        $installer->setAppUrl($domain);

        // Installation type
        if (($settings['default_installation_type'] ?? 'symlink') === 'symlink') {
            $installer->setSymlinkInstallation();
        } else {
            $installer->setStandaloneInstallation();
        }

        // Database config
        if ($dbDriver === 'mysql' && !empty($dbCredentials)) {
            $installer->setDatabaseDriver('mysql');
            $installer->setDatabaseHost($dbCredentials['host']);
            $installer->setDatabaseName($dbCredentials['name']);
            $installer->setDatabaseUsername($dbCredentials['user']);
            $installer->setDatabasePassword($dbCredentials['password']);
        } else {
            $installer->setDatabaseDriver('sqlite');
        }

        // Admin credentials
        $username = Str::random(8);
        $installer->setAdminEmail($username . '@' . $domain);
        $installer->setAdminUsername($username);
        $installer->setAdminPassword(Str::random(8));

        // PHP binary
        $phpVersion = $this->virtualmin->getPhpVersion($domain) ?? '8.3';
        $installer->setPhpSbin('php' . $phpVersion);

        // Run installation
        $status = $installer->run();

        if (isset($status['success']) && $status['success']) {
            // Record installation
            $installation = MicroweberInstallation::create([
                'domain_name' => $domain,
                'installation_path' => $installPath,
                'app_version' => 'latest',
                'installation_type' => ($settings['default_installation_type'] ?? 'symlink'),
                'system_username' => $user,
            ]);

            // Apply whitelabel
            $this->applyWhitelabel($installPath);

            // Apply env vars
            $this->applyEnvVars($installation);

            Log::info("Microweber installed successfully for $domain");
        } else {
            Log::error("Microweber installation failed for $domain", $status ?? []);
        }
    }

    public function onDomainDeleted(string $domain): void
    {
        MicroweberInstallation::where('domain_name', $domain)->delete();
        Log::info("Microweber installation record removed for $domain");
    }

    public function onDomainModified(string $domain, string $user, string $home): void
    {
        $installation = MicroweberInstallation::where('domain_name', $domain)->first();
        if (!$installation) return;

        // Clear Microweber cache
        $result = Process::run(
            "sudo -u $user php {$installation->installation_path}/artisan cache:clear"
        );

        Log::info("Microweber cache cleared for $domain");
    }

    private function getSettings(): array
    {
        return setting('microweber') ?? [];
    }

    private function applyWhitelabel(string $installPath): void
    {
        try {
            $sharedAppPath = config('microweber.sharedPaths.app');
            $apply = new \MicroweberPackages\SharedServerScripts\MicroweberWhitelabelWebsiteApply();
            $apply->setWebPath($installPath);
            $apply->setSharedPath($sharedAppPath);
            $apply->apply();
        } catch (\Exception $e) {
            Log::warning("Whitelabel apply failed: " . $e->getMessage());
        }
    }

    private function applyEnvVars(MicroweberInstallation $installation): void
    {
        try {
            $envSettings = setting('microweber.env_vars');
            if (empty($envSettings)) return;

            $envApply = new \MicroweberPackages\SharedServerScripts\MicroweberEnvFileWebsiteApply();
            $envApply->setWebPath($installation->installation_path);

            $envVars = [];
            if (!empty($envSettings['custom_env'])) {
                foreach (explode("\n", $envSettings['custom_env']) as $line) {
                    $line = trim($line);
                    if (empty($line) || !str_contains($line, '=')) continue;
                    [$key, $value] = explode('=', $line, 2);
                    $envVars[trim($key)] = trim($value);
                }
            }

            $envApply->applyEnvVars($envVars);
        } catch (\Exception $e) {
            Log::warning("Env vars apply failed: " . $e->getMessage());
        }
    }
}
```

---

## Models to Remove (PhyrePanel-specific)

| Model | Replacement |
|-------|-------------|
| `App\Models\Domain` | `VirtualminApiService::getDomain()` |
| `App\Models\HostingSubscription` | Virtualmin Virtual Server |
| `App\Models\HostingPlan` | Virtualmin Plan |
| `App\Models\Database` | `VirtualminApiService::createDatabase()` |
| `App\Models\DatabaseUser` | Virtualmin manages DB users |
| `App\Models\PhyreServer` | Removed (no multi-server) |
| `App\Models\Customer` | Keep but simplify (remove Phyre API sync) |
| `App\Models\Backup` | `VirtualminApiService::backupDomain()` |
| `App\Models\CronJob` | Virtualmin manages cron |
| `App\Models\DomainSslCertificate` | `VirtualminApiService::requestLetsEncrypt()` |

---

## Files to Remove from Laravel App

```
app/Actions/CreateLinuxWebUser.php       → Virtualmin creates users
app/Actions/GetLinuxUser.php             → Virtualmin manages users
app/Actions/ApacheWebsiteDelete.php      → Virtualmin manages Apache
app/Jobs/ApacheBuild.php                 → Virtualmin manages Apache
app/VirtualHosts/                        → Entire directory (Virtualmin manages vhosts)
app/ShellApi.php                         → Replace with Symfony Process
app/MasterDomain.php                     → Virtualmin handles
app/SupportedApplicationTypes.php        → Virtualmin handles PHP versions
app/ApacheParser.php                     → Virtualmin handles Apache
app/Installers/                          → PhyrePanel-specific
app/Events/DomainIsCreated.php           → Webhooks from plugin
app/Events/DomainIsDeleted.php           → Webhooks from plugin
app/Events/DomainIsChanged.php           → Webhooks from plugin
app/Events/ModelDomainDeleting.php       → Not needed
app/Models/Domain.php                    → VirtualminApiService
app/Models/HostingSubscription.php       → Virtualmin
app/Models/HostingPlan.php               → Virtualmin
app/Models/Database.php                  → VirtualminApiService
app/Models/DatabaseUser.php              → Virtualmin
app/Models/PhyreServer.php              → Removed
app/Models/DomainSslCertificate.php     → Virtualmin
app/Models/Backup.php                    → Virtualmin
app/Models/HostingSubscriptionBackup.php → Virtualmin
app/Models/HostingSubscriptionFtpAccount.php → Virtualmin
app/Models/RemoteBackupServer.php        → Virtualmin
app/Models/RemoteDatabaseServer.php      → Virtualmin
app/Models/GitRepository.php             → Optional, keep if needed
app/Models/GitSshKey.php                 → Optional, keep if needed
app/Models/CronJob.php                   → Virtualmin
app/Models/FileItem.php                  → Optional
app/Models/PHPMyAdminSSOToken.php        → Virtualmin phpMyAdmin integration
app/ApiSDK/                              → PhyrePanel API SDK — remove
app/BackupStorage.php                    → Virtualmin backups
app/Filament/                            → PhyrePanel admin UI — rebuild for Virtualmin
app/Services/HostingSubscriptionService.php → VirtualminApiService
```

---

## New Shell Executor

### File: `app/Microweber/Shell/Adapters/VirtualminShellExecutor.php`

```php
<?php

namespace App\Microweber\Shell\Adapters;

use Illuminate\Support\Facades\Process;
use MicroweberPackages\SharedServerScripts\Shell\Adapters\IShellExecutor;

class VirtualminShellExecutor implements IShellExecutor
{
    public function executeFile(string $file, array $args): mixed
    {
        $result = Process::run($file . ' ' . implode(' ', array_map('escapeshellarg', $args)));
        return $result->output();
    }

    public function executeCommand(array $command, $path, $args): mixed
    {
        $commandLine = implode(' ', $command);
        $result = Process::path($path)->run($commandLine);
        return $result->output();
    }
}
```

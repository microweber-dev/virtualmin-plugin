# 03 — Laravel Dashboard: Virtualmin CLI Integration

> **Purpose**: Replace all PhyrePanel infrastructure calls with **direct Virtualmin CLI commands** executed as root. The dashboard lives at `/usr/share/microweber/virtualmin-plugin` and has its own Nginx web server.

---

## Architecture Change Summary

```
BEFORE (PhyrePanel):
  Laravel App → ShellApi / Direct shell_exec() → Linux commands
  Laravel App → Eloquent Models (Domain, HostingSubscription, etc.) → SQLite/MySQL

AFTER (Virtualmin):
  Laravel App (as ROOT at /usr/share/microweber/virtualmin-plugin)
    → Process::run('virtualmin create-domain ...') → Virtualmin CLI
    → Eloquent Models (MicroweberInstallation only) → SQLite
  Virtualmin Plugin → Webhook/Direct DB → Laravel App
```

### Key Differences from Previous Plan

| Aspect | Previous Plan | Updated Plan |
|--------|--------------|--------------|
| **Location** | `/home/control/public_html` (as a Virtual Server) | `/usr/share/microweber/virtualmin-plugin` (system-level) |
| **Runs as** | Domain user | **root** |
| **Web server** | Domain's Apache vhost | **Own Nginx on port 8443 with SSL** |
| **Virtualmin access** | Remote API (HTTP to port 10000) | **CLI commands directly** (`virtualmin ...`) |
| **Database** | MySQL (domain's DB) | **Dedicated MySQL** (`microweber_manager` DB) |
| **Supervisor** | Queue worker only | **Full stack**: PHP-FPM/serve + queue + scheduler |

---

## Installation Location

```
/usr/share/microweber/
├── latest/                              ← Shared MW app (downloaded)
│   ├── artisan
│   ├── config/
│   ├── public/
│   ├── src/
│   ├── vendor/
│   ├── Modules/
│   └── Templates/
└── virtualmin-plugin/                   ← THIS LARAVEL APP
    ├── app/
    ├── artisan
    ├── bootstrap/
    ├── composer.json
    ├── config/
    ├── database/
    ├── public/
    │   └── index.php                    ← Nginx serves this
    ├── resources/
    ├── routes/
    ├── storage/
    │   ├── logs/
    │   ├── framework/
    │   └── app/
    ├── vendor/
    ├── .env
    └── node_modules/                    ← (after npm install + build)
```

---

## New Service: `VirtualminCliService`

Uses direct CLI commands instead of Remote API. Runs as root so no `sudo` needed.

### File: `app/Services/VirtualminCliService.php`

```php
<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;

class VirtualminCliService
{
    /**
     * Run a virtualmin CLI command and return parsed JSON output.
     */
    protected function run(string $program, array $params = []): array
    {
        $args = ['virtualmin', $program];

        foreach ($params as $key => $value) {
            if ($value === '' || $value === true) {
                $args[] = "--{$key}";
            } else {
                $args[] = "--{$key}";
                $args[] = $value;
            }
        }

        // Add --json flag for parseable output
        $args[] = '--json';

        $commandLine = implode(' ', array_map('escapeshellarg', $args));

        Log::debug("Virtualmin CLI: $commandLine");

        $result = Process::timeout(120)->run($commandLine);

        if ($result->failed()) {
            Log::error("Virtualmin CLI failed: $commandLine", [
                'exit_code' => $result->exitCode(),
                'stderr' => $result->errorOutput(),
                'stdout' => $result->output(),
            ]);
        }

        // Try to parse as JSON, fall back to raw output
        $json = json_decode($result->output(), true);
        if ($json !== null) {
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
     * Run a virtualmin command and return raw text output (for commands without --json).
     */
    protected function runRaw(string $program, array $params = []): string
    {
        $args = ['virtualmin', $program];

        foreach ($params as $key => $value) {
            if ($value === '' || $value === true) {
                $args[] = "--{$key}";
            } else {
                $args[] = "--{$key}";
                $args[] = $value;
            }
        }

        $commandLine = implode(' ', array_map('escapeshellarg', $args));
        $result = Process::timeout(120)->run($commandLine);

        return $result->output();
    }

    // ============================================================
    // Domain Management
    // ============================================================

    public function listDomains(): array
    {
        $output = $this->runRaw('list-domains', ['name-only' => true]);
        $domains = array_filter(array_map('trim', explode("\n", $output)));
        return $domains;
    }

    public function getDomain(string $domain): ?array
    {
        return $this->run('list-domains', [
            'domain' => $domain,
            'multiline' => true,
        ]);
    }

    public function createDomain(string $domain, string $password, array $extra = []): array
    {
        $params = array_merge([
            'domain' => $domain,
            'pass' => $password,
            'web' => true,
            'dns' => true,
            'unix' => true,
            'mode' => 'fcgid', // Use CGI/FCGID execution mode instead of FPM for performance
        ], $extra);

        return $this->run('create-domain', $params);
    }

    public function deleteDomain(string $domain): array
    {
        return $this->run('delete-domain', ['domain' => $domain]);
    }

    public function getDomainUser(string $domain): ?string
    {
        $output = $this->runRaw('list-domains', [
            'domain' => $domain,
            'user-only' => true,
        ]);
        return trim($output) ?: null;
    }

    public function getDomainHome(string $domain): ?string
    {
        $output = $this->runRaw('list-domains', [
            'domain' => $domain,
            'home-only' => true,
        ]);
        return trim($output) ?: null;
    }

    // ============================================================
    // Database Management
    // ============================================================

    public function createDatabase(string $domain, string $dbName, string $type = 'mysql'): array
    {
        return $this->run('create-database', [
            'domain' => $domain,
            'name' => $dbName,
            'type' => $type,
        ]);
    }

    public function deleteDatabase(string $domain, string $dbName, string $type = 'mysql'): array
    {
        return $this->run('delete-database', [
            'domain' => $domain,
            'name' => $dbName,
            'type' => $type,
        ]);
    }

    public function listDatabases(string $domain): array
    {
        return $this->run('list-databases', ['domain' => $domain]);
    }

    // ============================================================
    // PHP Version Management
    // ============================================================

    public function getPhpVersion(string $domain): ?string
    {
        $output = $this->runRaw('list-php-versions', ['domain' => $domain]);
        // Parse version from output
        if (preg_match('/(\d+\.\d+)/', $output, $matches)) {
            return $matches[1];
        }
        return null;
    }

    public function setPhpVersion(string $domain, string $version): array
    {
        return $this->run('set-php-directory', [
            'domain' => $domain,
            'version' => $version,
        ]);
    }

    public function listAvailablePhpVersions(): array
    {
        $output = $this->runRaw('list-available-php', []);
        $versions = array_filter(array_map('trim', explode("\n", $output)));
        return $versions;
    }

    // ============================================================
    // SSL Management
    // ============================================================

    public function requestLetsEncrypt(string $domain): array
    {
        return $this->run('generate-letsencrypt-cert', [
            'domain' => $domain,
            'renew' => '2',
            'web' => true,
        ]);
    }

    // ============================================================
    // Backup Management
    // ============================================================

    public function backupDomain(string $domain, string $dest): array
    {
        return $this->run('backup-domain', [
            'domain' => $domain,
            'dest' => $dest,
            'all-features' => true,
        ]);
    }

    public function restoreDomain(string $domain, string $source): array
    {
        return $this->run('restore-domain', [
            'domain' => $domain,
            'source' => $source,
            'all-features' => true,
        ]);
    }

    // ============================================================
    // Server Info
    // ============================================================

    public function getServerInfo(): array
    {
        return $this->run('info', []);
    }

    public function listPlans(): array
    {
        return $this->run('list-plans', []);
    }

    // ============================================================
    // Feature Management
    // ============================================================

    public function enableFeature(string $domain, string $feature): array
    {
        return $this->run('enable-feature', [
            'domain' => $domain,
            $feature => true,
        ]);
    }

    public function disableFeature(string $domain, string $feature): array
    {
        return $this->run('disable-feature', [
            'domain' => $domain,
            $feature => true,
        ]);
    }
}
```

---

## New Config: `config/virtualmin.php`

```php
<?php

return [
    // Dashboard port (Nginx)
    'dashboard_port' => env('MW_DASHBOARD_PORT', 8443),
    'dashboard_url' => env('MW_DASHBOARD_URL', 'https://localhost:8443'),

    // Virtualmin binary path (usually just 'virtualmin' in PATH when root)
    'cli_path' => env('VIRTUALMIN_CLI_PATH', 'virtualmin'),

    // CLI timeout in seconds
    'cli_timeout' => env('VIRTUALMIN_CLI_TIMEOUT', 120),

    // Webhook security
    'webhook_key' => env('VIRTUALMIN_WEBHOOK_KEY', ''),

    // Paths
    'app_path' => '/usr/share/microweber/virtualmin-plugin',
    'shared_mw_path' => '/usr/share/microweber/latest',
];
```

---

## `.env` File

Located at `/usr/share/microweber/virtualmin-plugin/.env`:

```env
APP_NAME="Microweber Manager"
APP_ENV=production
APP_KEY=base64:GENERATE_THIS
APP_DEBUG=false
APP_URL=https://localhost:8443

# Dedicated MySQL database for the local Laravel dashboard
# (Must create 'microweber_plugin' user and 'microweber_manager' DB via MySQL CLI before running migrations)
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=microweber_manager
DB_USERNAME=microweber_plugin
DB_PASSWORD=YOUR_SECURE_PASSWORD

# Dashboard web server port
MW_DASHBOARD_PORT=8443
MW_DASHBOARD_URL=https://your-server-ip:8443

# Virtualmin CLI (no credentials needed — running as root)
VIRTUALMIN_CLI_PATH=virtualmin
VIRTUALMIN_CLI_TIMEOUT=120

# Webhook security
VIRTUALMIN_WEBHOOK_KEY=generate_a_random_key_here

# Microweber shared paths
MW_SHARED_APP=/usr/share/microweber/latest
MW_SHARED_MODULES=/usr/share/microweber/latest/Modules
MW_SHARED_TEMPLATES=/usr/share/microweber/latest/Templates

# Queue (use database driver with MySQL, or Redis if available)
QUEUE_CONNECTION=database

# Logging
LOG_CHANNEL=daily
LOG_LEVEL=info
```

---

## Webhook Controller (from Virtualmin Plugin)

Since the dashboard runs on its own port, the Virtualmin plugin sends webhooks to `https://localhost:8443/api/virtualmin/webhook`:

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

---

## `MicroweberInstallationService` (Updated for CLI)

### File: `app/Services/MicroweberInstallationService.php`

```php
<?php

namespace App\Services;

use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use App\Models\MicroweberInstallation;

class MicroweberInstallationService
{
    protected VirtualminCliService $virtualmin;

    public function __construct(VirtualminCliService $virtualmin)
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
                // CLI command — we're already root, no auth needed
                $this->virtualmin->createDatabase($domain, $dbName, 'mysql');
                $dbCredentials = [
                    'driver' => 'mysql',
                    'host' => 'localhost',
                    'name' => "{$user}_{$dbName}",
                    'user' => $user,
                    'password' => '', // Virtualmin sets this
                ];
            } catch (\Exception $e) {
                Log::warning("MySQL creation failed for $domain, falling back to SQLite: " . $e->getMessage());
                $dbDriver = 'sqlite';
            }
        }

        // Get PHP version from Virtualmin
        $phpVersion = $this->virtualmin->getPhpVersion($domain) ?? '8.3';

        // Use shared-server-scripts MicroweberInstaller
        $installer = new \MicroweberPackages\SharedServerScripts\MicroweberInstaller();
        $installer->setChownUser($user);
        $installer->enableChownAfterInstall();
        $installer->setPath($installPath);
        $installer->setSourcePath(config('microweber.sharedPaths.app'));
        $installer->setLanguage($settings['default_installation_language'] ?? 'en');
        $installer->setAppUrl($domain);

        if (($settings['default_installation_type'] ?? 'symlink') === 'symlink') {
            $installer->setSymlinkInstallation();
        } else {
            $installer->setStandaloneInstallation();
        }

        if ($dbDriver === 'mysql' && !empty($dbCredentials)) {
            $installer->setDatabaseDriver('mysql');
            $installer->setDatabaseHost($dbCredentials['host']);
            $installer->setDatabaseName($dbCredentials['name']);
            $installer->setDatabaseUsername($dbCredentials['user']);
            $installer->setDatabasePassword($dbCredentials['password']);
        } else {
            $installer->setDatabaseDriver('sqlite');
        }

        $username = Str::random(8);
        $installer->setAdminEmail($username . '@' . $domain);
        $installer->setAdminUsername($username);
        $installer->setAdminPassword(Str::random(8));
        $installer->setPhpSbin('php' . $phpVersion);

        $status = $installer->run();

        if (isset($status['success']) && $status['success']) {
            $installation = MicroweberInstallation::create([
                'domain_name' => $domain,
                'system_username' => $user,
                'home_directory' => $home,
                'installation_path' => $installPath,
                'app_version' => 'latest',
                'installation_type' => ($settings['default_installation_type'] ?? 'symlink'),
                'status' => 'active',
            ]);

            $this->applyWhitelabel($installPath);
            $this->applyEnvVars($installation);

            Log::info("Microweber installed successfully for $domain at $installPath");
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

        // Running as root — can execute directly
        Process::run("sudo -u $user php {$installation->installation_path}/artisan cache:clear");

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

## Files to Remove from Laravel App (Same as Before)

All PhyrePanel-specific models, actions, jobs, events, and infrastructure code — see [01-phyre-audit.md](./01-phyre-audit.md) for the full list.

---

## New Shell Executor (Simplified — Running as Root)

```php
<?php

namespace App\Microweber\Shell\Adapters;

use Illuminate\Support\Facades\Process;
use MicroweberPackages\SharedServerScripts\Shell\Adapters\IShellExecutor;

class VirtualminShellExecutor implements IShellExecutor
{
    public function executeFile(string $file, array $args): mixed
    {
        // Running as root — direct execution
        $command = $file . ' ' . implode(' ', array_map('escapeshellarg', $args));
        $result = Process::timeout(300)->run($command);

        return [
            'output' => $result->output(),
            'exit_code' => $result->exitCode(),
        ];
    }

    public function executeCommand(array $command, $path, $args): mixed
    {
        $commandLine = implode(' ', $command);
        $result = Process::path($path)->timeout(300)->run($commandLine);

        return [
            'output' => $result->output(),
            'exit_code' => $result->exitCode(),
        ];
    }
}
```

---

## Why CLI Over Remote API?

| Factor | CLI (our choice) | Remote API |
|--------|-----------------|------------|
| **Auth** | None needed (running as root) | Requires user/pass or API key |
| **Speed** | Faster (no HTTP overhead) | Slower (HTTP + TLS) |
| **Reliability** | No network dependency | Port 10000 must be reachable |
| **Security** | Already root, no credentials stored | Must store root password in `.env` |
| **Flexibility** | Full `virtualmin` CLI options | Limited to what Remote API exposes |
| **JSON output** | `--json` flag available | Always JSON |
| **Complexity** | Simpler (just shell exec) | Requires HTTP client setup |

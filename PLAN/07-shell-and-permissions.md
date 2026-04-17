# 07 — Shell Execution & File Permissions Under Virtualmin

> **Purpose**: How shell commands, file ownership, and permissions work differently under Virtualmin vs PhyrePanel.

---

## PhyrePanel Shell Execution (Old)

### `App\ShellApi`

PhyrePanel had a custom `ShellApi` class that wrapped shell execution:

```php
class ShellApi
{
    public static function exec(string $command, array $args = []): mixed
    {
        // Wraps shell_exec() or proc_open()
        // Returns ['output' => '...', 'exit_code' => 0]
    }

    public static function safeDelete(string $path, array $allowedPaths): void
    {
        // Validates path is within allowed directories before deleting
    }
}
```

### `PhyreShellExecutor`

The Microweber module had its own shell adapter implementing `IShellExecutor`:

```php
class PhyreShellExecutor implements IShellExecutor
{
    public function executeFile(string $file, array $args): mixed
    {
        return ShellApi::exec($file, $args);
    }

    public function executeCommand(array $command, $path, $args): mixed
    {
        return ShellApi::exec(implode(' ', $command));
    }
}
```

### Command Execution Pattern

```php
// In RunInstallationCommands job:
$fullCommand = "cd {$installationPath} && sudo -u {$username} php {$artisanPath} {$command}";
ShellApi::exec($fullCommand);

// Post-command permission fix:
ShellApi::exec("chown -R {$username}:{$username} {$installationPath}");
ShellApi::exec("chmod -R 775 {$storagePath}");
```

---

## Virtualmin Shell Execution (New)

### Replace `ShellApi` with Laravel's `Process` Facade

Laravel 10+ has a built-in `Process` facade (Symfony Process wrapper):

```php
use Illuminate\Support\Facades\Process;

// Simple command
$result = Process::run('ls -la /home/user');
echo $result->output();

// Run as specific user
$result = Process::run("sudo -u {$username} php {$artisan} cache:clear");

// With working directory
$result = Process::path($installationPath)
    ->run("sudo -u {$username} php artisan cache:clear");

// With timeout
$result = Process::timeout(120)
    ->run("sudo -u {$username} composer dump-autoload");

// Check success
if ($result->successful()) {
    Log::info('Command succeeded: ' . $result->output());
} else {
    Log::error('Command failed: ' . $result->errorOutput());
}
```

### New `VirtualminShellExecutor`

```php
<?php

namespace App\Microweber\Shell\Adapters;

use Illuminate\Support\Facades\Process;
use MicroweberPackages\SharedServerScripts\Shell\Adapters\IShellExecutor;

class VirtualminShellExecutor implements IShellExecutor
{
    public function executeFile(string $file, array $args): mixed
    {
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

## File Permissions Strategy

### Virtualmin Conventions

Virtualmin creates this directory structure per domain:

```
/home/username/                 drwx--x--x  username:username
├── public_html/                drwxr-xr-x  username:username
├── cgi-bin/                    drwxr-xr-x  username:username
├── logs/                       drwxr-xr-x  username:username
├── etc/                        drwxr-xr-x  username:username
│   └── php.ini                 
├── tmp/                        drwxrwxrwt  username:username
└── .acme/                      (Let's Encrypt)
```

### Microweber Under Virtualmin

```
/home/username/                 drwx--x--x  username:username
├── public_html → microweber/public   (SYMLINK)
├── microweber/                 drwxr-xr-x  username:username
│   ├── config/
│   │   └── microweber.php
│   ├── storage/                drwxrwxr-x  username:username  (775)
│   │   ├── framework/
│   │   ├── logs/
│   │   └── database.sqlite
│   ├── userfiles/              drwxrwxr-x  username:username  (775)
│   │   ├── cache/
│   │   ├── media/
│   │   └── modules/
│   ├── public/                 drwxr-xr-x  username:username
│   │   ├── index.php
│   │   ├── storage → ../storage/app/public
│   │   └── cgi-bin/
│   ├── .env
│   └── artisan
└── logs/                       (Virtualmin manages)
```

### Permission Rules

| Path | Owner | Mode | Notes |
|------|-------|------|-------|
| `/home/username/` | `username:username` | `0711` | Home directory |
| `/home/username/microweber/` | `username:username` | `0755` | MW root |
| `/home/username/microweber/storage/` | `username:username` | `0775` | Writable by web server |
| `/home/username/microweber/storage/framework/` | `username:username` | `0775` | Cache, views, sessions |
| `/home/username/microweber/userfiles/` | `username:username` | `0775` | User uploads |
| `/home/username/microweber/public/` | `username:username` | `0755` | Web root |
| `/home/username/microweber/.env` | `username:username` | `0644` | Config file |
| `/home/username/microweber/config/` | `username:username` | `0755` | MW config |

### Permission Fix Command

In `RunInstallationCommands::runArtisanCommand()`, after executing a command:

```php
// OLD (PhyrePanel)
$chownCommand = "chown -R {$username}:{$username} {$installationPath}";
ShellApi::exec($chownCommand);

// NEW (Virtualmin)
Process::run("chown -R {$username}:{$username} {$installationPath}");
Process::run("chmod -R 755 {$installationPath}");
Process::run("chmod -R 775 {$installationPath}/storage");
Process::run("chmod -R 775 {$installationPath}/userfiles");

if (is_dir("{$installationPath}/public/storage")) {
    Process::run("chmod -R 775 {$installationPath}/public/storage");
}
```

---

## Running Commands as Domain User

### Why `sudo -u`?

The Laravel dashboard runs as `root` (or a privileged user). Microweber artisan commands must run as the domain owner to ensure:
- Files created by the command are owned by the correct user
- The web server (Apache) can read/write files via group permissions
- Security isolation between domains

### Virtualmin vs PhyrePanel

**No change** — both use `sudo -u {username}`:

```php
// Same pattern in both systems:
$command = "sudo -u {$username} php {$installationPath}/artisan cache:clear";
```

The only difference is **how we get `{$username}`**:

```php
// OLD: From HostingSubscription model
$username = $hostingSubscription->system_username;

// NEW: From MicroweberInstallation record (stored at install time)
$username = $installation->system_username;

// OR: From Virtualmin API
$username = $this->virtualmin->getDomainUser($installation->domain_name);
```

**Recommendation**: Store `system_username` on the `MicroweberInstallation` model at installation time. This avoids an API call for every command execution.

---

## Web Server Integration

### PhyrePanel (Old)
- Managed Apache vhosts itself via `ApacheVirtualHostSettings` DTO
- Ran `ApacheBuild` job to rebuild all configs
- Custom PHP CGI wrapper creation
- Direct `shell_exec()` for Apache restart

### Virtualmin (New)
- **Virtualmin handles ALL web server config**
- No Apache config management in our code
- No CGI wrapper creation (Virtualmin manages PHP-FPM/CGI)
- No Apache restarts from our code

The only web server interaction our code has is the `public_html` symlink:
```bash
ln -s /home/user/microweber/public /home/user/public_html
```

This happens in the install script, not in Apache config.

---

## Security Considerations

### Path Validation

Replace `ShellApi::safeDelete()` with explicit validation:

```php
class SafeFileOperations
{
    private static array $protectedPaths = [
        '/', '/etc', '/usr', '/var', '/root', '/boot',
    ];

    public static function safeDelete(string $path): void
    {
        $realPath = realpath($path);
        
        if (!$realPath || !str_starts_with($realPath, '/home/')) {
            throw new \Exception("Refusing to delete path outside /home/: $path");
        }
        
        foreach (self::$protectedPaths as $protected) {
            if ($realPath === $protected) {
                throw new \Exception("Refusing to delete protected path: $path");
            }
        }
        
        Process::run("rm -rf " . escapeshellarg($realPath));
    }
}
```

### Command Injection Prevention

Always use `escapeshellarg()` or `Process` facade with arrays:

```php
// ✅ SAFE: Using Process facade
Process::run([
    'sudo', '-u', $username,
    'php', "$installationPath/artisan",
    'cache:clear'
]);

// ✅ SAFE: Using escapeshellarg
$cmd = sprintf(
    'sudo -u %s php %s cache:clear',
    escapeshellarg($username),
    escapeshellarg("$installationPath/artisan")
);
Process::run($cmd);

// ❌ UNSAFE: String interpolation
Process::run("sudo -u $username php $installationPath/artisan $command");
```

---

## Summary of Changes

| Area | Old (PhyrePanel) | New (Virtualmin) |
|------|-------------------|-------------------|
| Shell wrapper | `ShellApi::exec()` | `Process::run()` |
| Shell adapter | `PhyreShellExecutor` | `VirtualminShellExecutor` |
| User lookup | `HostingSubscription->system_username` | `MicroweberInstallation->system_username` |
| Apache config | `ApacheVirtualHostSettings` + `ApacheBuild` | *Virtualmin handles* |
| PHP CGI wrappers | Manual creation in Domain model | *Virtualmin handles* |
| SSL certificates | `SecureDomain` job | *Virtualmin handles* |
| File path safety | `ShellApi::safeDelete()` | `SafeFileOperations::safeDelete()` |
| Permission fix | `shell_exec('chown...')` | `Process::run('chown...')` |

# 01 — PhyrePanel Microweber Module: Complete Audit

> **Purpose**: Understand every piece of the old system before migrating. Each section maps to a migration action.

---

## Module Structure

> The original tree was kept under `__old/PhyrePanel-main/` during
> the migration. Now archived on the `legacy/phyrepanel` branch
> (`git checkout legacy/phyrepanel -- __old/PhyrePanel-main/` to
> bring it back into a working tree); the path below is preserved
> as it was during the audit so the cross-references in the rest
> of this document still resolve.

```
PhyrePanel-main/web/Modules/Microweber/
├── App/
│   ├── Actions/
│   │   └── MicroweberScanner.php            → Scans domains for MW installations
│   ├── Console/Commands/
│   │   ├── DownloadMicroweber.php            → Artisan: download MW core
│   │   ├── ReinstallMicroweberInstallations.php → Artisan: reinstall all
│   │   ├── RunInstallationCommand.php        → Artisan: run cmd on all installations
│   │   └── RunVendorAssetsSymlink.php        → Artisan: vendor symlinks
│   ├── Http/                                 → (API/Web routes - unused currently)
│   ├── Models/
│   │   └── MicroweberInstallation.php        → Core data model
│   └── Providers/
│       └── MicroweberServiceProvider.php     → Module boot/register
├── Database/migrations/
│   └── 2024_04_02_create_microweber_installations_table.php
├── Filament/Clusters/
│   ├── MicroweberCluster.php                 → Filament nav cluster
│   └── Microweber/
│       ├── Pages/
│       │   ├── EnvVars.php                   → Env variable management page
│       │   ├── Settings.php                  → General settings page
│       │   ├── Utilities.php                 → Bulk operations page
│       │   ├── Version.php                   → Version/update management page
│       │   └── Whitelabel.php                → Whitelabel config page
│       └── Resources/
│           ├── InstallationResource.php      → Filament CRUD resource
│           └── InstallationResource/Pages/
│               └── ListInstallations.php     → List page
├── Jobs/
│   ├── DownloadMicroweber.php                → Download MW core + modules + templates
│   ├── RunInstallationCommands.php           → Execute artisan/composer cmds per installation
│   ├── UpdateEnvVarsToWebsites.php           → Apply env vars to all installations
│   └── UpdateWhitelabelToWebsites.php        → Apply whitelabel to all installations
├── Listeners/
│   ├── DomainIsCreatedListener.php           → ★ CRITICAL: Auto-installs MW on new domains
│   ├── DomainIsDeletedListener.php           → Cleanup on domain deletion
│   └── DomainIsChangedListener.php           → Cache clear on domain change
├── Shell/Adapters/
│   └── PhyreShellExecutor.php                → Shell execution adapter (Phyre-specific)
├── MicroweberApacheVirtualHostConfig.php      → Apache open_basedir config
├── MicroweberBackupConfig.php                 → Backup exclusion paths
├── MicroweberComposerClientHelper.php         → Composer client for MW package servers
├── PostInstall.php                            → Module post-install hook
├── config/config.php                          → Shared paths configuration
├── module.json                                → Module metadata
└── resources/                                 → Blade views for Filament pages
```

---

## Core PhyrePanel Models (NOT in Microweber module)

These models handle server infrastructure that **Virtualmin will replace**:

### `App\Models\Domain`
- **Fields**: `domain`, `domain_root`, `domain_public`, `home_root`, `ip`, `hosting_subscription_id`, `server_application_type`, `server_application_settings`, `status`
- **Boot hooks**:
  - `created` → Sets paths like `/home/{user}/public_html`, configures Apache vhost, fires `DomainIsCreated` event
  - `saved` → Rebuilds Apache config, runs SSL cert job
  - `deleting` → Cleans up files via `ShellApi::safeDelete()`
  - `deleted` → Dispatches `ApacheBuild`, fires `DomainIsDeleted` event
- **Methods**: `configureVirtualHost()` — builds Apache vhost config (PHP/Node/Python/Ruby)
- **Migration action**: ❌ **DELETE** — Virtualmin manages domains. Replace with a thin `VirtualminDomain` DTO or API response wrapper

### `App\Models\HostingSubscription`
- **Fields**: `domain`, `customer_id`, `hosting_plan_id`, `system_username`, `system_password`, `setup_date`, `expiry_date`
- **Boot hooks**:
  - `creating` → Creates Linux user via `CreateLinuxWebUser`
  - `created` → Creates main `Domain` record
  - `deleting` → Deletes Linux user, removes home dir, deletes related domains
- **Migration action**: ❌ **DELETE** — Virtualmin's "Virtual Server" replaces this entirely

### `App\Models\HostingPlan`
- **Fields**: `name`, `disk_space`, `bandwidth`, `databases`, etc., plus `additional_services` (array with `'microweber'` flag), `default_server_application_type`, `default_server_application_settings`
- **Migration action**: ❌ **DELETE** — Virtualmin "Plans" replace this. The `additional_services` array check for `microweber` moves to the Virtualmin plugin's `feature_setup()`

### `App\Models\Customer`
- **Fields**: `name`, `username`, `password`, `email`, `phone`, `address`, etc.
- **Migration action**: ⚠️ **ADAPT** — Can keep a local `Customer` model but remove PhyreServer API sync. Virtualmin users/resellers replace this

### `App\Models\Database` / `App\Models\DatabaseUser`
- **Migration action**: ❌ **DELETE** — Virtualmin manages MySQL databases per domain

---

## Microweber-Specific Models

### `MicroweberInstallation`
- **Table**: `microweber_installations`
- **Fields**: `domain_id`, `app_version`, `installation_type` (symlink/standalone), `installation_path`, `template`, `template_screenshot_url`, `db_*` fields, `admin_*` fields
- **Relations**: `domain()` → has one Domain
- **Migration action**: ✅ **KEEP & MODIFY** — Change `domain_id` to reference Virtualmin domain identifier (domain name string or Webmin ID)

---

## Event Listeners (Migration-Critical)

### `DomainIsCreatedListener` ★ MOST IMPORTANT FILE
This is the core auto-installation logic. On domain creation:

1. Checks if hosting plan has `'microweber'` in `additional_services`
2. Determines PHP version from hosting plan settings
3. Creates MySQL database if configured (via `HostingSubscriptionService`)
4. Calls `MicroweberInstaller` with:
   - Path, source path, language, app URL
   - Symlink vs standalone mode
   - Database credentials
   - Admin email/username/password
   - PHP binary path
5. If successful:
   - Applies whitelabel settings
   - Creates `MicroweberInstallation` record
   - Symlinks `public/` → `public_html`
   - Applies env vars

**Migration action**: 🔄 **REWRITE** — This logic splits into:
- **Virtualmin plugin** (`feature_setup`) triggers the installation
- **Laravel service class** handles the MW-specific installation logic
- **Virtualmin API** handles database creation instead of `HostingSubscriptionService`

### `DomainIsDeletedListener`
- Simply runs `MicroweberScanner::handle()` to clean up stale installation records
- **Migration action**: 🔄 **REWRITE** — Virtualmin plugin `feature_delete()` triggers cleanup

### `DomainIsChangedListener`
- Clears Microweber cache on domain changes
- **Migration action**: 🔄 **REWRITE** — Virtualmin plugin `feature_modify()` or Laravel webhook

---

## Jobs

### `DownloadMicroweber`
- Downloads MW core, modules, and templates to `/usr/share/microweber/latest`
- Uses `MicroweberComposerClientHelper` for package servers
- Calls `microweber:reinstall-installations` after download
- **Migration action**: ✅ **KEEP** — No PhyrePanel dependency. Only change: remove `ShellApi` for chmod, use standard `chmod()`

### `RunInstallationCommands`
- Runs artisan/composer commands on all (or specific) installations
- Uses `ShellApi::exec()` for shell execution
- Runs as domain owner via `sudo -u {username}`
- **Migration action**: 🔄 **ADAPT** — Replace `ShellApi` with Symfony Process. Get `system_username` from Virtualmin API instead of `HostingSubscription` model

### `UpdateEnvVarsToWebsites`
- Applies custom env vars from settings to all MW `.env` files
- **Migration action**: ✅ **KEEP** — No PhyrePanel dependency

### `UpdateWhitelabelToWebsites`
- Applies whitelabel settings (favicon, branding) to shared app path and all installations
- **Migration action**: ✅ **KEEP** — No PhyrePanel dependency

---

## Filament Pages

### `Version` page
- Shows current/latest MW version, templates, modules, languages
- Download/update button dispatches `DownloadMicroweber` job
- **Migration action**: ✅ **KEEP** — Fully MW-specific, no PhyrePanel dependency

### `Settings` page
- Installation defaults: template, language, type (symlink/standalone)
- Database driver (MySQL/SQLite)
- Update channel, auto-update toggles
- Website manager (WHMCS/MW SaaS)
- **Migration action**: ✅ **KEEP** — All MW-specific settings

### `Whitelabel` page
- License key verification via `Client::consumeLicense()`
- Brand name, favicon, logos, support URLs, marketplace config
- **Migration action**: ✅ **KEEP** — All MW-specific

### `EnvVars` page
- Custom environment variables editor (KEY=VALUE textarea)
- On save, dispatches `UpdateEnvVarsToWebsites`
- **Migration action**: ✅ **KEEP** — All MW-specific

### `Utilities` page
- Bulk actions: Clear cache, composer dump, vendor symlinks, reload modules, custom command
- Per-installation actions
- **Migration action**: 🔄 **ADAPT** — Replace `ShellApi` in `RunInstallationCommands` job

### `InstallationResource`
- Filament table listing all MW installations with domain, version, type, template
- **Migration action**: 🔄 **ADAPT** — Domain relation changes

---

## Shell Execution

### `PhyreShellExecutor`
- Implements `IShellExecutor` interface from `microweber-packages/shared-server-scripts`
- Delegates to PhyrePanel's `ShellApi::exec()`
- **Migration action**: 🔄 **REPLACE** — Create `VirtualminShellExecutor` using Symfony Process component

---

## External Dependencies (Composer Packages)

| Package | Purpose | Keep? |
|---------|---------|-------|
| `microweber-packages/shared-server-scripts` | MW installer, scanner, downloader, whitelabel | ✅ Yes |
| `microweber-packages/composer-client` | MW package server communication | ✅ Yes |
| `fintech-systems/virtualmin-api` OR Guzzle | Virtualmin Remote API client | 🆕 New |
| `outerweb/filament-settings` | Settings pages base | ✅ Yes |

---

## PhyrePanel-Specific Code to Remove

| File/Class | Reason |
|-----------|--------|
| `App\ShellApi` | PhyrePanel shell wrapper → replace with Symfony Process |
| `App\Actions\CreateLinuxWebUser` | Virtualmin creates users |
| `App\Actions\GetLinuxUser` | Virtualmin manages users |
| `App\Jobs\ApacheBuild` | Virtualmin manages Apache |
| `App\VirtualHosts\*` | Virtualmin manages vhosts |
| `App\Models\Domain` | Virtualmin manages domains |
| `App\Models\HostingSubscription` | Virtualmin manages virtual servers |
| `App\Models\HostingPlan` | Virtualmin manages plans |
| `App\Models\Database` / `DatabaseUser` | Virtualmin manages databases |
| `App\Models\PhyreServer` | Removed entirely |
| `App\Events\DomainIsCreated` / `DomainIsDeleted` / `DomainIsChanged` | Replaced by Virtualmin plugin hooks + webhooks |
| `Modules\SSLManager\*` | Virtualmin manages SSL |
| `App\MasterDomain` | Virtualmin handles this |
| `App\SupportedApplicationTypes` | Virtualmin handles PHP versions |

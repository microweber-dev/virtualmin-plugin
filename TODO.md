# TODO — PhyrePanel → Virtualmin Migration for Microweber

> Full plan documents: [PLAN/00-overview.md](PLAN/00-overview.md)

---

## Phase 1: Research & Planning ✅

- [x] Audit PhyrePanel Microweber module — [PLAN/01-phyre-audit.md](PLAN/01-phyre-audit.md)
- [x] Design Virtualmin plugin (`virtualmin-microweber`) — [PLAN/02-virtualmin-plugin.md](PLAN/02-virtualmin-plugin.md)
- [x] Plan Laravel dashboard migration — [PLAN/03-laravel-dashboard.md](PLAN/03-laravel-dashboard.md)
- [x] Map domain lifecycle events — [PLAN/04-domain-lifecycle.md](PLAN/04-domain-lifecycle.md)
- [x] Document Microweber installer logic — [PLAN/05-microweber-installer.md](PLAN/05-microweber-installer.md)
- [x] Plan Filament UI migration — [PLAN/06-filament-ui.md](PLAN/06-filament-ui.md)
- [x] Plan shell execution & permissions — [PLAN/07-shell-and-permissions.md](PLAN/07-shell-and-permissions.md)
- [x] Plan database migrations — [PLAN/08-database-migrations.md](PLAN/08-database-migrations.md)
- [x] Write deployment guide — [PLAN/09-deployment.md](PLAN/09-deployment.md)
- [x] Write test plan — [PLAN/10-testing.md](PLAN/10-testing.md)

---

## Phase 2: Virtualmin Plugin (Perl)

> Reference: [PLAN/02-virtualmin-plugin.md](PLAN/02-virtualmin-plugin.md)

- [ ] Create plugin directory structure
  - [ ] `module.info`
  - [ ] `virtualmin-microweber-lib.pl` — helper functions
  - [ ] `config` + `config.info` — module configuration
  - [ ] `lang/en` — English language strings
  - [ ] `help/intro.html` — help page
- [ ] Implement `virtual_feature.pl`
  - [ ] `feature_name()` / `feature_label()`
  - [ ] `feature_check()` — PHP + shared MW files validation
  - [ ] `feature_depends()` — require "web" feature
  - [ ] `feature_setup($d)` — install MW on domain creation
  - [ ] `feature_delete($d)` — cleanup on domain deletion
  - [ ] `feature_disable($d)` / `feature_enable($d)` — suspend/unsuspend
  - [ ] `feature_links($d)` — dashboard & admin links in menu
  - [ ] `feature_webmin($d, $all)` — domain owner access
  - [ ] `feature_backup($d, $file)` / `feature_restore($d, $file)`
- [ ] Create `index.cgi` — main module page with link to Laravel dashboard
- [ ] Write shell scripts
  - [ ] `scripts/install-microweber.sh` — MW installation script
  - [ ] `scripts/uninstall-microweber.sh` — MW uninstallation script
  - [ ] `scripts/scan-installations.sh` — scan for MW installations
- [ ] Implement webhook notification to Laravel dashboard
- [ ] Package as `.wbm.gz` for distribution
- [ ] Test on Ubuntu 24.04 + Virtualmin
- [ ] Test on AlmaLinux 9 + Virtualmin
- [ ] Document installation in README

---

## Phase 3: Laravel Dashboard — Infrastructure

> Reference: [PLAN/03-laravel-dashboard.md](PLAN/03-laravel-dashboard.md)

### 3A. Remove PhyrePanel Code

- [ ] Remove PhyrePanel models
  - [ ] `App\Models\Domain`
  - [ ] `App\Models\HostingSubscription`
  - [ ] `App\Models\HostingPlan`
  - [ ] `App\Models\Database` / `DatabaseUser`
  - [ ] `App\Models\PhyreServer`
  - [ ] `App\Models\Backup` / `HostingSubscriptionBackup`
  - [ ] `App\Models\DomainSslCertificate`
  - [ ] `App\Models\CronJob`
  - [ ] `App\Models\RemoteBackupServer` / `RemoteDatabaseServer`
  - [ ] `App\Models\PHPMyAdminSSOToken`
  - [ ] `App\Models\HostingSubscriptionFtpAccount`
- [ ] Remove PhyrePanel actions & services
  - [ ] `App\Actions\CreateLinuxWebUser`
  - [ ] `App\Actions\GetLinuxUser`
  - [ ] `App\Actions\ApacheWebsiteDelete`
  - [ ] `App\Services\HostingSubscriptionService`
- [ ] Remove PhyrePanel jobs
  - [ ] `App\Jobs\ApacheBuild`
- [ ] Remove PhyrePanel infrastructure
  - [ ] `App\ShellApi`
  - [ ] `App\VirtualHosts\` (entire directory)
  - [ ] `App\ApacheParser`
  - [ ] `App\MasterDomain`
  - [ ] `App\SupportedApplicationTypes`
  - [ ] `App\Installers\` (directory)
  - [ ] `App\ApiSDK\` (directory)
  - [ ] `App\BackupStorage`
- [ ] Remove PhyrePanel events
  - [ ] `App\Events\DomainIsCreated`
  - [ ] `App\Events\DomainIsDeleted`
  - [ ] `App\Events\DomainIsChanged`
  - [ ] `App\Events\ModelDomainDeleting`
- [ ] Remove PhyrePanel Filament pages
  - [ ] `App\Filament\` (core panel pages — replace with Virtualmin-focused ones)
- [ ] Remove old PhyrePanel Microweber listeners
  - [ ] `Modules\Microweber\Listeners\DomainIsCreatedListener`
  - [ ] `Modules\Microweber\Listeners\DomainIsDeletedListener`
  - [ ] `Modules\Microweber\Listeners\DomainIsChangedListener`
- [ ] Remove PhyrePanel shell adapter
  - [ ] `Modules\Microweber\Shell\Adapters\PhyreShellExecutor`

### 3B. Add Virtualmin Integration

- [ ] Install Virtualmin API package (`fintech-systems/virtualmin-api` or use Guzzle)
- [ ] Create `config/virtualmin.php` configuration file
- [ ] Add Virtualmin env vars to `.env.example`
- [ ] Create `App\Services\VirtualminApiService`
  - [ ] `listDomains()`
  - [ ] `getDomain()` / `getDomainUser()` / `getDomainHome()`
  - [ ] `createDatabase()` / `deleteDatabase()` / `listDatabases()`
  - [ ] `getPhpVersion()` / `setPhpVersion()`
  - [ ] `requestLetsEncrypt()`
  - [ ] `backupDomain()` / `restoreDomain()`
- [ ] Create `App\Services\MicroweberInstallationService`
  - [ ] `onDomainCreated()` — MW installation logic (from old listener)
  - [ ] `onDomainDeleted()` — cleanup logic
  - [ ] `onDomainModified()` — cache clear logic
- [ ] Create `App\Http\Controllers\VirtualminWebhookController`
  - [ ] Handle `installed` event
  - [ ] Handle `deleted` event
  - [ ] Handle `modified` event
- [ ] Create webhook security middleware
- [ ] Add webhook route to `routes/api.php`
- [ ] Create `App\Microweber\Shell\Adapters\VirtualminShellExecutor`

---

## Phase 4: Database Migrations

> Reference: [PLAN/08-database-migrations.md](PLAN/08-database-migrations.md)

- [ ] Create migration: add `domain_name`, `system_username`, `home_directory`, `status` to `microweber_installations`
- [ ] Create migration: drop `domain_id` column from `microweber_installations`
- [ ] Create migration: drop PhyrePanel tables (domains, hosting_subscriptions, etc.)
- [ ] Create migration: `virtualmin_webhook_logs` table (optional)
- [ ] Update `MicroweberInstallation` model
  - [ ] Add new fillable fields
  - [ ] Add scopes (`active`, `forDomain`, `forUser`)
  - [ ] Add accessors (`admin_url`, `frontend_url`, `public_path`, `storage_path`)
  - [ ] Remove `domain()` relation (was FK to PhyrePanel domains table)
- [ ] Run and verify migrations

---

## Phase 5: Filament UI Updates

> Reference: [PLAN/06-filament-ui.md](PLAN/06-filament-ui.md)

### Keep (no changes)

- [ ] Verify `Version` page works without PhyrePanel
- [ ] Verify `Whitelabel` page works without PhyrePanel
- [ ] Verify `EnvVars` page works without PhyrePanel

### Adapt

- [ ] Update `Settings` page — remove SSL-related setting
- [ ] Update `Utilities` page — verify jobs work with new shell executor
- [ ] Update `InstallationResource` — replace `domain.domain` with `domain_name`
- [ ] Update `MicroweberCluster` — rename navigation group

### Build New

- [ ] Create `Domains` page — list Virtualmin domains with MW status
- [ ] Create `ServerStatus` widget — server overview dashboard

---

## Phase 6: Update Jobs

> Reference: [PLAN/07-shell-and-permissions.md](PLAN/07-shell-and-permissions.md)

- [ ] Update `RunInstallationCommands` job
  - [ ] Replace `ShellApi::exec()` with `Process::run()`
  - [ ] Get `system_username` from `MicroweberInstallation` model instead of `HostingSubscription`
  - [ ] Update permission fix commands
- [ ] Update `DownloadMicroweber` job
  - [ ] Replace `ShellApi::exec()` with `Process::run()` for chmod
  - [ ] Update shared path references
- [ ] Verify `UpdateEnvVarsToWebsites` job — should work as-is
- [ ] Verify `UpdateWhitelabelToWebsites` job — should work as-is

---

## Phase 7: Artisan Commands

- [ ] Update `microweber:download` command
- [ ] Update `microweber:reinstall-installations` command
- [ ] Update `microweber:run-command` command
- [ ] Update `microweber:run-vendor-assets-symlink` command
- [ ] Create new command: `microweber:scan-installations` (using Virtualmin API)

---

## Phase 8: Deployment Setup

> Reference: [PLAN/09-deployment.md](PLAN/09-deployment.md)

- [ ] Set up test Virtualmin server (Ubuntu 24.04 or AlmaLinux 9)
- [ ] Install Virtualmin plugin on test server
- [ ] Deploy Laravel dashboard as a Virtual Server
- [ ] Configure Apache document root for Laravel
- [ ] Set up Supervisor for queue workers
- [ ] Set up cron for Laravel scheduler
- [ ] Download Microweber shared files
- [ ] Request SSL certificate for dashboard

---

## Phase 9: Testing

> Reference: [PLAN/10-testing.md](PLAN/10-testing.md)

### Unit Tests

- [ ] `VirtualminApiServiceTest` — API calls with HTTP mocking
- [ ] `MicroweberInstallationServiceTest` — domain lifecycle handlers
- [ ] `MicroweberInstallationTest` — model scopes, accessors, fillable
- [ ] `VirtualminShellExecutorTest` — shell execution adapter

### Integration Tests

- [ ] `VirtualminWebhookTest` — webhook endpoint auth + handlers
- [ ] `MigrationTest` — schema validation

### Manual Tests (on test server)

- [ ] Plugin registration in Virtualmin
- [ ] Domain creation with MW feature
- [ ] Domain deletion with cleanup
- [ ] Feature links in Virtualmin domain menu
- [ ] Backup & restore with MW
- [ ] MySQL database provisioning
- [ ] SQLite database provisioning
- [ ] Symlink installation type
- [ ] Standalone installation type
- [ ] Whitelabel apply to all sites
- [ ] Env vars apply to all sites
- [ ] Bulk cache clear
- [ ] Bulk composer dump
- [ ] Version update/download
- [ ] Dashboard accessible and functional

---

## Phase 10: Documentation & Packaging

- [ ] Update project `README.md` with Virtualmin-specific content
- [ ] Write plugin installation guide
- [ ] Write Laravel dashboard admin guide
- [ ] Create `.wbm.gz` package for Virtualmin plugin
- [ ] Create deployment script/ansible playbook
- [ ] Tag v1.0.0 release

---

## Quick Links

| Document | Description |
|----------|-------------|
| [00-overview.md](PLAN/00-overview.md) | Architecture overview & project summary |
| [01-phyre-audit.md](PLAN/01-phyre-audit.md) | Complete PhyrePanel module audit |
| [02-virtualmin-plugin.md](PLAN/02-virtualmin-plugin.md) | Perl plugin design & code |
| [03-laravel-dashboard.md](PLAN/03-laravel-dashboard.md) | Laravel API services & webhook controller |
| [04-domain-lifecycle.md](PLAN/04-domain-lifecycle.md) | Event flow & sequence diagrams |
| [05-microweber-installer.md](PLAN/05-microweber-installer.md) | MW installation logic deep dive |
| [06-filament-ui.md](PLAN/06-filament-ui.md) | Filament page migration details |
| [07-shell-and-permissions.md](PLAN/07-shell-and-permissions.md) | Shell execution & file permissions |
| [08-database-migrations.md](PLAN/08-database-migrations.md) | Database schema changes |
| [09-deployment.md](PLAN/09-deployment.md) | Server deployment guide |
| [10-testing.md](PLAN/10-testing.md) | Test plan & checklists |

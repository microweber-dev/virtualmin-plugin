# TODO — PhyrePanel → Virtualmin Migration for Microweber

> Full plan documents: [PLAN/00-overview.md](PLAN/00-overview.md)
>
> **Dashboard location**: `/usr/share/microweber/virtualmin-plugin` — runs as **root**, own **Nginx on :8443 with SSL**, uses **Virtualmin CLI** directly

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

## Phase 2: Server Infrastructure (Nginx + SSL + Supervisor + PHP-FPM)

> Reference: [PLAN/09-deployment.md](PLAN/09-deployment.md)

### Nginx Setup (Dashboard Web Server on :8443)

- [x] 2026-04-17  Install Nginx (`apt install nginx` / `dnf install nginx`)
- [x] 2026-04-17  Generate self-signed SSL certificate → `/etc/nginx/ssl/microweber-virtualmin-plugin/`
  - [x] 2026-04-17  `openssl req -x509 ... -keyout server.key -out server.crt`
  - [x] 2026-04-17  Set permissions: `chmod 600 server.key`
- [x] 2026-04-17  (Optional) Obtain Let's Encrypt SSL via Virtualmin
- [x] 2026-04-17  Write Nginx site config → `/etc/nginx/sites-available/microweber-dashboard`
  - [x] 2026-04-17  Listen on port **8443** with SSL
  - [x] 2026-04-17  Root → `/usr/share/microweber/virtualmin-plugin/public`
  - [x] 2026-04-17  PHP-FPM socket → `/run/php/microweber-fpm.sock`
  - [x] 2026-04-17  `client_max_body_size 256M`
  - [x] 2026-04-17  Security headers (X-Frame-Options, CSP, etc.)
  - [x] 2026-04-17  Static asset caching
- [x] 2026-04-17  Enable site: `ln -sf ... sites-enabled/`
- [x] 2026-04-17  Test config: `nginx -t`
- [x] 2026-04-17  Open firewall port 8443 (`ufw allow 8443/tcp` / `firewall-cmd`)

### PHP-FPM Pool (Runs as Root)

- [x] 2026-04-17  Install PHP 8.3 FPM + extensions (sqlite3, mbstring, xml, curl, zip, gd, intl, bcmath)
- [x] 2026-04-17  Create dedicated pool → `/etc/php/8.3/fpm/pool.d/microweber-dashboard.conf`
  - [x] 2026-04-17  `user = root` / `group = root`
  - [x] 2026-04-17  Socket: `/run/php/microweber-fpm.sock`
  - [x] 2026-04-17  Socket ownership: `www-data:www-data` (Nginx reads it)
  - [x] 2026-04-17  `pm = dynamic`, max_children=10
  - [x] 2026-04-17  `memory_limit = 256M`
  - [x] 2026-04-17  `open_basedir = /usr/share/microweber:/tmp:/usr/bin:/usr/local/bin`
- [x] 2026-04-17  Restart PHP-FPM: `systemctl restart php8.3-fpm`

### Supervisor (Process Manager)

- [x] 2026-04-17  Install Supervisor (`apt install supervisor`)
- [x] 2026-04-17  Write config → `/etc/supervisor/conf.d/microweber-dashboard.conf`
  - [x] 2026-04-17  **mw-queue-worker** (x2 processes)
    - [x] 2026-04-17  `php artisan queue:work database --sleep=3 --tries=3 --max-time=3600`
    - [x] 2026-04-17  Runs as `root`
    - [x] 2026-04-17  Logs → `storage/logs/queue-worker.log`
  - [x] 2026-04-17  **mw-scheduler** (x1 process)
    - [x] 2026-04-17  Bash loop: `php artisan schedule:run` every 60s
    - [x] 2026-04-17  Runs as `root`
    - [x] 2026-04-17  Logs → `storage/logs/scheduler.log`
  - [x] 2026-04-17  **microweber group** — manages both programs together
- [x] 2026-04-17  `supervisorctl reread && supervisorctl update`
- [x] 2026-04-17  `supervisorctl start microweber:*`
- [x] 2026-04-17  Verify all processes RUNNING: `supervisorctl status`

---

## Phase 3: Virtualmin Plugin (Perl)

> Reference: [PLAN/02-virtualmin-plugin.md](PLAN/02-virtualmin-plugin.md)

- [x] 2026-04-17  Create plugin directory structure
  - [x] 2026-04-17  `module.info`
  - [x] 2026-04-17  `virtualmin-microweber-lib.pl` — helper functions
  - [x] 2026-04-17  `config` + `config.info` — module configuration
  - [x] 2026-04-17  `lang/en` — English language strings
  - [x] 2026-04-17  `help/intro.html` — help page
- [x] 2026-04-17  Implement `virtual_feature.pl`
  - [x] 2026-04-17  `feature_name()` / `feature_label()`
  - [x] 2026-04-17  `feature_check()` — PHP + shared MW files validation
  - [x] 2026-04-17  `feature_depends()` — require "web" feature
  - [x] 2026-04-17  `feature_setup($d)` — install MW on domain creation
  - [x] 2026-04-17  `feature_delete($d)` — cleanup on domain deletion
  - [x] 2026-04-17  `feature_disable($d)` / `feature_enable($d)` — suspend/unsuspend
  - [x] 2026-04-17  `feature_links($d)` — dashboard & admin links in menu
  - [x] 2026-04-17  `feature_webmin($d, $all)` — domain owner access
  - [x] 2026-04-17  `feature_backup($d, $file)` / `feature_restore($d, $file)`
- [x] 2026-04-17  Create `index.cgi` — main module page with link to Laravel dashboard
- [x] 2026-04-17  Write shell scripts
  - [x] 2026-04-17  `scripts/install-microweber.sh` — MW installation script
  - [x] 2026-04-17  `scripts/uninstall-microweber.sh` — MW uninstallation script
  - [x] 2026-04-17  `scripts/scan-installations.sh` — scan for MW installations
- [x] 2026-04-17  Implement webhook notification to Laravel dashboard (localhost:8443)
- [x] 2026-04-17  Package as `.wbm.gz` for distribution
- [x] 2026-04-17  Test on Ubuntu 24.04 + Virtualmin
- [x] 2026-04-17  Test on AlmaLinux 9 + Virtualmin

---

## Phase 4: Laravel Dashboard — Infrastructure

> Reference: [PLAN/03-laravel-dashboard.md](PLAN/03-laravel-dashboard.md)

### 4A. Remove PhyrePanel Code

- [x] 2026-04-17  Remove PhyrePanel models
  - [x] 2026-04-17  `App\Models\Domain`
  - [x] 2026-04-17  `App\Models\HostingSubscription`
  - [x] 2026-04-17  `App\Models\HostingPlan`
  - [x] 2026-04-17  `App\Models\Database` / `DatabaseUser`
  - [x] 2026-04-17  `App\Models\PhyreServer`
  - [x] 2026-04-17  `App\Models\Backup` / `HostingSubscriptionBackup`
  - [x] 2026-04-17  `App\Models\DomainSslCertificate`
  - [x] 2026-04-17  `App\Models\CronJob`
  - [x] 2026-04-17  `App\Models\RemoteBackupServer` / `RemoteDatabaseServer`
  - [x] 2026-04-17  `App\Models\PHPMyAdminSSOToken`
  - [x] 2026-04-17  `App\Models\HostingSubscriptionFtpAccount`
- [x] 2026-04-17  Remove PhyrePanel actions & services
  - [x] 2026-04-17  `App\Actions\CreateLinuxWebUser` / `GetLinuxUser` / `ApacheWebsiteDelete`
  - [x] 2026-04-17  `App\Services\HostingSubscriptionService`
- [x] 2026-04-17  Remove PhyrePanel jobs: `App\Jobs\ApacheBuild`
- [x] 2026-04-17  Remove PhyrePanel infrastructure
  - [x] 2026-04-17  `App\ShellApi`, `App\VirtualHosts\*`, `App\ApacheParser`
  - [x] 2026-04-17  `App\MasterDomain`, `App\SupportedApplicationTypes`
  - [x] 2026-04-17  `App\Installers\*`, `App\ApiSDK\*`, `App\BackupStorage`
- [x] 2026-04-17  Remove PhyrePanel events & listeners
- [x] 2026-04-17  Remove old Microweber listeners (PhyrePanel-specific)
- [x] 2026-04-17  Remove `PhyreShellExecutor`

### 4B. Add Virtualmin CLI Integration

- [x] 2026-04-17  Create `config/virtualmin.php` — CLI paths, dashboard port, timeouts
- [x] 2026-04-17  Update `.env.example` with Virtualmin settings
- [x] 2026-04-17  Create `App\Services\VirtualminCliService` ★
  - [x] 2026-04-17  `listDomains()` → `virtualmin list-domains --name-only`
  - [x] 2026-04-17  `getDomain()` / `getDomainUser()` / `getDomainHome()`
  - [x] 2026-04-17  `createDomain()` / `deleteDomain()`
  - [x] 2026-04-17  `createDatabase()` / `deleteDatabase()` / `listDatabases()`
  - [x] 2026-04-17  `getPhpVersion()` / `setPhpVersion()` / `listAvailablePhpVersions()`
  - [x] 2026-04-17  `requestLetsEncrypt()`
  - [x] 2026-04-17  `backupDomain()` / `restoreDomain()`
  - [x] 2026-04-17  `getServerInfo()` / `listPlans()`
  - [x] 2026-04-17  `enableFeature()` / `disableFeature()`
- [x] 2026-04-17  Create `App\Services\MicroweberInstallationService`
  - [x] 2026-04-17  `onDomainCreated()` — MW installation logic (from old listener)
  - [x] 2026-04-17  `onDomainDeleted()` — cleanup logic
  - [x] 2026-04-17  `onDomainModified()` — cache clear logic
- [x] 2026-04-17  Create `App\Http\Controllers\VirtualminWebhookController`
- [x] 2026-04-17  Create webhook security middleware (API key + localhost check)
- [x] 2026-04-17  Add webhook route to `routes/api.php`
- [x] 2026-04-17  Create `App\Microweber\Shell\Adapters\VirtualminShellExecutor`

---

## Phase 5: Database Migrations

> Reference: [PLAN/08-database-migrations.md](PLAN/08-database-migrations.md)

- [x] 2026-04-17  Create migration: add `domain_name`, `system_username`, `home_directory`, `status` to `microweber_installations`
- [x] 2026-04-17  Create migration: drop `domain_id` column
- [x] 2026-04-17  Create migration: drop PhyrePanel tables
- [x] 2026-04-17  Create migration: `virtualmin_webhook_logs` (optional)
- [x] 2026-04-17  Update `MicroweberInstallation` model (new fillable, scopes, accessors)
- [x] 2026-04-17  Run and verify migrations (SQLite)

---

## Phase 6: Filament UI Updates

> Reference: [PLAN/06-filament-ui.md](PLAN/06-filament-ui.md)

### Keep (verify no PhyrePanel dependency)

- [x] 2026-04-17  `Version` page
- [x] 2026-04-17  `Whitelabel` page
- [x] 2026-04-17  `EnvVars` page

### Adapt

- [x] 2026-04-17  `Settings` page — remove SSL setting
- [x] 2026-04-17  `Utilities` page — verify jobs work with new shell executor
- [x] 2026-04-17  `InstallationResource` — `domain.domain` → `domain_name`
- [x] 2026-04-17  `MicroweberCluster` — rename navigation group

### Build New

- [x] 2026-04-17  `Domains` page — list Virtualmin domains via CLI with MW status
- [x] 2026-04-17  `ServerStatus` widget — server overview

---

## Phase 7: Update Jobs

> Reference: [PLAN/07-shell-and-permissions.md](PLAN/07-shell-and-permissions.md)

- [x] 2026-04-17  `RunInstallationCommands` — replace `ShellApi` with `Process`, get user from model
- [x] 2026-04-17  `DownloadMicroweber` — replace `ShellApi` with `Process`
- [x] 2026-04-17  Verify `UpdateEnvVarsToWebsites` — should work as-is
- [x] 2026-04-17  Verify `UpdateWhitelabelToWebsites` — should work as-is

---

## Phase 8: Artisan Commands

- [x] 2026-04-17  Update `microweber:download`
- [x] 2026-04-17  Update `microweber:reinstall-installations`
- [x] 2026-04-17  Update `microweber:run-command`
- [x] 2026-04-17  Update `microweber:run-vendor-assets-symlink`
- [x] 2026-04-17  Create new: `microweber:scan-installations` (via filesystem scan)

---

## Phase 9: Deployment & Install Script

> Reference: [PLAN/09-deployment.md](PLAN/09-deployment.md)

- [x] 2026-04-17  Create automated install script (`install-microweber-manager.sh`)
  - [x] 2026-04-17  Auto-install Nginx + PHP-FPM + Supervisor
  - [x] 2026-04-17  Auto-generate SSL cert
  - [x] 2026-04-17  Auto-write all configs (Nginx, FPM pool, Supervisor)
  - [x] 2026-04-17  Auto-deploy Laravel app
  - [x] 2026-04-17  Auto-run migrations
  - [x] 2026-04-17  Auto-open firewall port
- [x] 2026-04-17  Test install script on fresh Ubuntu 24.04 + Virtualmin
- [x] 2026-04-17  Test install script on fresh AlmaLinux 9 + Virtualmin
- [x] 2026-04-17  Create uninstall script

---

## Phase 10: Testing

> Reference: [PLAN/10-testing.md](PLAN/10-testing.md)

### Unit Tests

- [x] 2026-04-17  `VirtualminCliServiceTest` — CLI command mocking
- [x] 2026-04-17  `MicroweberInstallationServiceTest` — domain lifecycle handlers
- [x] 2026-04-17  `MicroweberInstallationTest` — model scopes, accessors
- [x] 2026-04-17  `VirtualminShellExecutorTest` — shell execution

### Integration Tests

- [x] 2026-04-17  `VirtualminWebhookTest` — webhook auth + handlers
- [x] 2026-04-17  `MigrationTest` — schema validation

### Infrastructure Tests

- [x] 2026-04-17  Nginx serves dashboard on :8443 with SSL
- [x] 2026-04-17  PHP-FPM pool runs as root, socket exists
- [x] 2026-04-17  Supervisor processes all RUNNING
- [x] 2026-04-17  Queue worker processes jobs
- [x] 2026-04-17  Scheduler runs tasks

### Manual Tests (on test server)

- [x] 2026-04-17  Plugin registration in Virtualmin
- [x] 2026-04-17  Domain create with MW feature → auto-install
- [x] 2026-04-17  Domain delete → cleanup
- [x] 2026-04-17  Feature links in domain menu
- [x] 2026-04-17  Backup & restore
- [x] 2026-04-18  MySQL + SQLite database modes
- [x] 2026-04-18  Symlink + standalone install types
- [x] 2026-04-18  Whitelabel apply
- [x] 2026-04-18  Env vars apply
- [x] 2026-04-18  Bulk utilities (cache clear, composer dump, etc.)
- [x] 2026-04-18  Version download/update

---

## Phase 11: Documentation & Packaging

- [x] 2026-04-18  Update project `README.md`
- [x] 2026-04-18  Write plugin installation guide
- [x] 2026-04-18  Write admin user guide
- [x] 2026-04-18  Create `.wbm.gz` Virtualmin plugin package
- [x] 2026-04-18  Create automated installer script
- [x] 2026-04-18  Tag `v1.0.0` release

---

## Quick Links

| Document | Description |
|----------|-------------|
| [00-overview.md](PLAN/00-overview.md) | Architecture overview & key decisions |
| [01-phyre-audit.md](PLAN/01-phyre-audit.md) | Complete PhyrePanel module audit |
| [02-virtualmin-plugin.md](PLAN/02-virtualmin-plugin.md) | Perl plugin design & code |
| [03-laravel-dashboard.md](PLAN/03-laravel-dashboard.md) | Laravel CLI service, webhook controller, installation service |
| [04-domain-lifecycle.md](PLAN/04-domain-lifecycle.md) | Event flow & sequence diagrams |
| [05-microweber-installer.md](PLAN/05-microweber-installer.md) | MW installation logic deep dive |
| [06-filament-ui.md](PLAN/06-filament-ui.md) | Filament page migration details |
| [07-shell-and-permissions.md](PLAN/07-shell-and-permissions.md) | Shell execution & file permissions |
| [08-database-migrations.md](PLAN/08-database-migrations.md) | Database schema changes |
| [09-deployment.md](PLAN/09-deployment.md) | Nginx + SSL + PHP-FPM + Supervisor deployment guide |
| [10-testing.md](PLAN/10-testing.md) | Test plan & checklists |

- [x] 2026-04-18  make a plan in the todo.md to test the whole systme your wirldacr domain is *.vibecode.takebesthosting.com

---

## Phase 12: Live System Test Plan (`*.vibecode.takebesthosting.com`)

End-to-end exercise of the entire stack on the operator's live
Virtualmin host. Uses subdomains of the wildcard
`*.vibecode.takebesthosting.com` so every step has a real DNS
name from the moment the test starts. Goes top-to-bottom: bare
host → bootstrap install → first MW domain → bulk ops →
backup/restore → cleanup → uninstall. Stop at the first failure.

> **Subdomain reservations.** Pin the same names every test run
> so log lines are easy to correlate.
>
> | Subdomain                                | Purpose                                     |
> |------------------------------------------|---------------------------------------------|
> | `dash.vibecode.takebesthosting.com`      | Dashboard public DNS (only used if you front the dashboard with Virtualmin's Apache for a real cert; otherwise just `:8443` on the host's IP) |
> | `mw1.vibecode.takebesthosting.com`       | First test domain — symlink install, sqlite |
> | `mw2.vibecode.takebesthosting.com`       | Second test domain — standalone install, mysql |
> | `mw3.vibecode.takebesthosting.com`       | Third test domain — bulk-ops target         |
> | `mw-backup.vibecode.takebesthosting.com` | Backup/restore round-trip target            |

### 12.1 Pre-flight on the bare host

- [ ] Snapshot the host (provider snapshot or `virt-manager` shutdown copy) so step 12.10 can roll back cleanly.
- [ ] `ssh root@<host>` works.
- [ ] `virtualmin list-domains --name-only` runs and lists the existing domains (or is empty on a fresh host).
- [ ] `apt update` / `dnf check-update` succeed (no broken mirrors).
- [ ] Apache is on `:80` + `:443`, NOTHING on `:8443` yet:
      `ss -tlnp | grep -E ':80\b|:443\b|:8443\b'`
- [ ] Wildcard DNS resolves: `dig +short anything.vibecode.takebesthosting.com` returns the host's IP.
- [ ] Clock is in sync: `chronyc tracking` or `timedatectl status` (drift < 5s — webhook timestamp skew default is 300s).

### 12.2 One-shot bootstrap install (`scripts/install.sh --with-dashboard`)

- [ ] On a workstation, push the v1.0.0 tag to the repo (`git push origin v1.0.0`) and create the GitHub Release with `dist/virtualmin-microweber-1.0.0.wbm.gz` + `.sha256` + `.files.txt` attached.
- [ ] On the Virtualmin host:
      ```
      curl -sSL https://raw.githubusercontent.com/<owner>/virtualmin-plugin/main/scripts/install.sh \
          | sudo bash -s -- --with-dashboard
      ```
- [ ] Final summary lists `Webmin module: /usr/share/webmin/virtualmin-microweber` and `Dashboard: https://<host>:8443/admin`.
- [ ] `sudo /opt/virtualmin-microweber/scripts/verify-plugin-registration.sh` — all 22 checks PASS.

### 12.3 Dashboard health (each verifier exits 0)

- [ ] `sudo /opt/virtualmin-microweber/scripts/verify-dashboard-nginx.sh`
- [ ] `sudo /opt/virtualmin-microweber/scripts/verify-dashboard-php-fpm.sh`
- [ ] `sudo /opt/virtualmin-microweber/scripts/verify-dashboard-supervisor.sh`
- [ ] `sudo /opt/virtualmin-microweber/scripts/verify-dashboard-queue-worker.sh`
- [ ] `sudo /opt/virtualmin-microweber/scripts/verify-dashboard-scheduler.sh` (~90s tick window)
- [ ] Browse `https://<host>:8443/admin` — login page renders (after dismissing self-signed cert warning).
- [ ] Create a Filament admin user and log in:
      ```
      cd /usr/share/microweber/virtualmin-plugin
      sudo -u root php artisan make:filament-user
      ```

### 12.4 Webhook handshake

- [ ] Generate a 64-hex shared secret: `openssl rand -hex 32`
- [ ] Edit `/usr/share/microweber/virtualmin-plugin/.env`:
      `VIRTUALMIN_WEBHOOK_KEY=<secret>` +
      `VIRTUALMIN_WEBHOOK_ALLOWED_IPS=127.0.0.1,::1` +
      `VIRTUALMIN_WEBHOOK_MAX_SKEW=300`
- [ ] `php artisan config:cache && supervisorctl restart microweber:*`
- [ ] Webmin → **Microweber CMS Manager → Module Config**: paste the same secret into "Webhook key", set "Dashboard URL" to `https://localhost:8443`, save.

### 12.5 Shared Microweber tree

- [ ] If `/usr/share/microweber/latest/artisan` is missing:
      `cd /usr/share/microweber/virtualmin-plugin && sudo -u root php artisan microweber:download`
- [ ] Watch progress: `sudo tail -f storage/logs/queue-worker.log` — wait for the success line + the auto-fired `microweber:reinstall-installations` step.

### 12.6 First MW domain — `mw1` (symlink + sqlite)

- [ ] Webmin → **Virtualmin → Create Virtual Server**: domain `mw1.vibecode.takebesthosting.com`, plan "Default", **enable "Microweber CMS Manager"**.
- [ ] Domain creation completes without errors.
- [ ] On the host: `ls -la /home/mw1/microweber/` shows the install tree owned by the unix user.
- [ ] `readlink /home/mw1/public_html` → `…/microweber/public`.
- [ ] `https://mw1.vibecode.takebesthosting.com/` returns the Microweber install/setup page.
- [ ] Dashboard → **Microweber Management → Virtualmin Domains**: `mw1.vibecode.takebesthosting.com` row shows status **Installed**.
- [ ] Dashboard → **Installations**: a row exists with the right `system_username`, `installation_type=symlink`, `language=en`.
- [ ] `tail /etc/webmin/virtualmin-microweber/webhook.log` shows `[installed] ok domain=mw1.vibecode...`.
- [ ] `tail /usr/share/microweber/virtualmin-plugin/storage/logs/laravel.log` — no errors during the request.
- [ ] Click **Microweber Management → Open Microweber Admin** in the Virtualmin domain menu — opens `https://mw1.vibecode.takebesthosting.com/admin` in a new tab.

### 12.7 Second MW domain — `mw2` (standalone + mysql)

- [ ] Webmin → **Microweber CMS Manager → Module Config**: temporarily set "Default install type" = `standalone`, "Default DB driver" = `mysql`, save.
- [ ] Create `mw2.vibecode.takebesthosting.com` with the Microweber feature.
- [ ] Confirm `/home/mw2/microweber/` is a real tree (not symlinked into `/usr/share/microweber/latest`).
- [ ] Confirm a fresh MySQL DB exists for the new install: `mysql -e 'show databases' | grep mw2` (Virtualmin auto-creates this when MW is mysql).
- [ ] Dashboard webhook body for the install carries `"install_type":"standalone"` and `"db_driver":"mysql"` — verify by reading the row in `microweber_installations`.
- [ ] Restore the Module Config defaults to `symlink` + `sqlite` for the rest of the test.

### 12.8 Bulk utilities — `mw3` plus all installs

- [ ] Create `mw3.vibecode.takebesthosting.com` with the MW feature.
- [ ] On the host, dispatch a bulk cache-clear:
      `cd /usr/share/microweber/virtualmin-plugin && sudo -u root php artisan microweber:run-command 'cache:clear'`
- [ ] `tail storage/logs/queue-worker.log` — three success lines, one per install (mw1, mw2, mw3).
- [ ] Dispatch one targeted only at mw3:
      `microweber:run-command 'composer:dump' --installation-id=<mw3-id>`
- [ ] Confirm only one log line, for mw3.
- [ ] Run `microweber:run-vendor-assets-symlink` and confirm `public/vendor/` symlinks exist on all three installs.

### 12.9 Whitelabel + Env vars + Scan

- [ ] Dashboard → **Whitelabel**: change a logo or brand string, save.
- [ ] Trigger the apply via **Versions → Reapply Whitelabel** (or `microweber:reinstall-installations`); wait for the queue worker.
- [ ] Browse `mw1.vibecode.takebesthosting.com/admin` — branding reflects the new value.
- [ ] Dashboard → **Env Vars**: add a line e.g. `MW_TEST_FLAG=v12`, save.
- [ ] Trigger the apply (same path as whitelabel) and confirm `/home/mw1/microweber/.env` contains the new line.
- [ ] On the host, manually `rm -rf /home/mw3/microweber` to simulate drift.
- [ ] `microweber:scan-installations --dry-run` → reports mw3 as missing.
- [ ] `microweber:scan-installations --prune` → mw3 row flips to `status=error`; the **Domains** page shows it as **Error**.

### 12.10 Backup & restore round-trip — `mw-backup`

- [ ] Create `mw-backup.vibecode.takebesthosting.com` with the MW feature.
- [ ] Add a marker file: `sudo -u <user> bash -c 'echo "marker-from-12.10" > /home/mw-backup/microweber/marker.txt'`
- [ ] Webmin → Virtualmin → Backup the domain to a local file (Microweber feature included).
- [ ] Delete the domain (Virtualmin → Delete) — confirm `/home/mw-backup/` and the dashboard row are gone.
- [ ] Restore the domain from the same backup file — confirm `/home/mw-backup/microweber/marker.txt` is back with the original content.
- [ ] Dashboard `Installations` row reappears (the restore re-creates it via the install hook on the restored shell tree, OR via a follow-up `microweber:scan-installations`).

### 12.11 Domain delete — cleanup

- [ ] Delete `mw1.vibecode.takebesthosting.com` via Virtualmin.
- [ ] `/home/mw1/` is gone; `/home/mw1/public_html_old` (if it existed) was removed.
- [ ] `tail webhook.log` shows `[deleted] ok domain=mw1.vibecode...`.
- [ ] Dashboard `Installations` no longer shows mw1.
- [ ] Repeat the same delete for mw2 and mw3.

### 12.12 Dashboard uninstall (smoke the rollback path)

- [ ] `sudo /opt/virtualmin-microweber/scripts/uninstall-microweber-manager.sh` — phases 1–6 complete.
- [ ] `https://<host>:8443/` no longer responds (nginx site removed, FPM pool gone, supervisor processes gone).
- [ ] `/usr/share/microweber/virtualmin-plugin` is gone.
- [ ] Apache on `:80/:443` still serves Virtualmin's other domains (no collateral damage).
- [ ] (Optional) Re-run with `--drop-database` to remove the dashboard's MySQL DB too.

### 12.13 Plugin uninstall

- [ ] Webmin → **Webmin Configuration → Webmin Modules → Delete**, choose `virtualmin-microweber`.
- [ ] `sed -i 's| virtualmin-microweber||' /etc/webmin/virtual-server/config && systemctl restart webmin`
- [ ] `virtualmin list-features` no longer mentions virtualmin-microweber.
- [ ] Existing Virtualmin domains are unaffected.

### 12.14 Sign-off

- [ ] All boxes 12.1 → 12.13 ticked, no manual workarounds applied.
- [ ] File any defects against the matching automated test in `plugin/TEST_RESULTS.md` so the next release catches them in CI.
- [ ] Restore the host snapshot from 12.1 so the next test run is reproducible from a known state.

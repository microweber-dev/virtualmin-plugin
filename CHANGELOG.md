# Changelog

All notable changes to virtualmin-microweber are recorded here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
the project follows semver.

## [1.0.0] — 2026-04-18

First production release. The PhyrePanel-era Microweber module
has been completely rewritten around Virtualmin's plugin hook
system + a standalone Laravel/Filament dashboard. Two artefacts
ship together:

1. **`dist/virtualmin-microweber-1.0.0.wbm.gz`** — the Webmin
   plugin Virtualmin loads at runtime.
2. **The Laravel dashboard** at
   `/usr/share/microweber/virtualmin-plugin`, served by its own
   nginx on `:8443` and supervised by supervisor.

### Added

- **Webmin plugin** (`plugin/`) implementing every Virtualmin
  feature hook the lifecycle needs: `feature_setup` /
  `feature_delete` / `feature_disable` / `feature_enable` /
  `feature_links` / `feature_webmin` / `feature_backup` /
  `feature_restore` / `feature_check` / `feature_depends`. Shell
  helpers under `plugin/scripts/` for install / uninstall /
  scan-installations.
- **HMAC-signed webhook** from the Perl plugin to the Laravel
  dashboard, verified by `App\Http\Middleware\VerifyVirtualminWebhook`
  with structured 401 reason codes (ip_not_allowed,
  webhook_key_mismatch, timestamp_skew_exceeded,
  signature_mismatch, …).
- **Laravel dashboard**: `App\Services\VirtualminCliService`
  wrapping every `virtualmin` CLI subcommand we need;
  `App\Services\MicroweberInstallationService` handling the
  domain-created / deleted / modified webhook events; Filament 5
  cluster with **Domains** + **Installations** + **Versions** +
  **Whitelabel** + **Env Vars** + **Settings** + **Utilities**
  pages and a **Server Status** widget.
- **Supervisor-managed background workers**: `mw-queue-worker`
  (`numprocs=2`, runs `php artisan queue:work database` as root)
  + `mw-scheduler` (bash loop running `php artisan schedule:run`
  every 60s, also as root).
- **Dedicated PHP-FPM pool** that runs as root (so the dashboard
  can shell out to `virtualmin` without sudo) with the socket
  owned by www-data so nginx can read it. Installer drops a
  systemd override that adds `-R` to the FPM master so the root
  pool actually starts.
- **Dedicated nginx site** on `:8443` (does NOT collide with
  Apache on :80/:443) with security headers, `http2 on`, and
  `client_max_body_size 256M`.
- **Operator scripts** (`scripts/`):
  - `install-microweber-manager.sh` / `uninstall-microweber-manager.sh`
    — full dashboard install/teardown (10 phases).
  - `install.sh` — one-shot `curl | sudo bash` bootstrap that
    fetches the latest `.wbm.gz` release, verifies SHA-256, and
    registers it with Virtualmin. `--with-dashboard` chains into
    the dashboard installer.
  - `package-plugin.sh` — builds the `.wbm.gz` + manifest +
    `.sha256`.
  - `validate-plugin.sh` — static checks (perl/bash syntax,
    config parity, file shape).
  - `test-plugin-on-target.sh` — full domain-lifecycle smoke
    test on a live Virtualmin host.
  - `verify-dashboard-{nginx,php-fpm,supervisor,queue-worker,scheduler}.sh`
    — operator-runnable checks for each layer of the dashboard.
  - `verify-plugin-registration.sh` — same for the plugin side.
  - `simulate-{domain-create-mw-install,domain-delete-mw-cleanup,feature-links,backup-restore,db-modes,install-types}.sh`
    — offline end-to-end simulators for every operator action,
    runnable in a Docker container without a live Virtualmin.
- **Database migrations**: `microweber_installations` (22
  columns, no `domain_id`, no secrets in DB), drop of every
  PhyrePanel-era table, `virtualmin_webhook_logs` for audit.
- **Documentation**: rewritten `README.md` (project overview),
  `docs/INSTALLATION.md` (operator step-by-step),
  `docs/USER_GUIDE.md` (Filament admin day-2 guide),
  `docs/RELEASE.md` (release recipe), `plugin/TEST_RESULTS.md`
  (running record of what's been verified end-to-end).

### Changed

- **Removed PhyrePanel infrastructure**: every PhyrePanel model
  (`Domain`, `HostingSubscription`, `HostingPlan`, `Database*`,
  `PhyreServer`, `Backup*`, `DomainSslCertificate`, `CronJob`,
  `RemoteBackupServer`, `RemoteDatabaseServer`,
  `PHPMyAdminSSOToken`, `HostingSubscriptionFtpAccount`),
  action (`CreateLinuxWebUser`, `GetLinuxUser`,
  `ApacheWebsiteDelete`), service (`HostingSubscriptionService`),
  job (`ApacheBuild`), and infra class (`ShellApi`,
  `VirtualHosts/*`, `ApacheParser`, `MasterDomain`,
  `SupportedApplicationTypes`, `Installers/*`, `ApiSDK/*`,
  `BackupStorage`, `PhyreShellExecutor`).
- **Jobs ported** from `ShellApi` exec wrappers to Laravel's
  `Process` facade with `sudo -u <user> -H` argv arrays so
  ownership is correct on every file the worker writes:
  `RunInstallationCommands` (cache:clear, composer:dump,
  microweber:vendor-assets-symlink, …) and `DownloadMicroweber`
  (the shared MW tree downloader).
- **`MicroweberInstallation` model**: `domain_id` foreign key
  removed; `domain_name`, `system_username`, `home_directory`,
  `status` columns added; default `status=active`; scopes
  `active()` / `disabled()` / `errored()`; accessors
  `admin_url`, `public_path`, `is_symlink_install`, etc.

### Fixed

- **`feature_setup()` was not propagating
  `default_install_type` / `default_db_driver`** from the module
  config to `install-microweber.sh`. The shell script's hardcoded
  defaults (`symlink`, `sqlite`) always won, so an admin who set
  `default_db_driver=mysql` got a webhook claiming mysql while
  the actual install was still sqlite. Fixed by appending both
  values to the shell-script argv (`fix+test:` `c164971`).

### Verified

Full end-to-end coverage in `plugin/TEST_RESULTS.md`. The unit +
feature suite is **90 tests / 210 assertions** all green
(`php artisan test`). All 6 offline `simulate-*.sh` scripts pass
in `ubuntu:24.04`. All 5 `verify-dashboard-*.sh` scripts pass in
their respective docker smoke setups. Plugin registration and
the `.wbm.gz` install path are verified end-to-end against a
freshly built archive.

[1.0.0]: https://github.com/boksiora/virtualmin-plugin/releases/tag/v1.0.0

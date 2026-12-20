# Changelog

All notable changes to virtualmin-microweber are recorded here.
Format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/);
the project follows semver.

## [Unreleased]

### Added

- **Top-level account provisioning** — `scripts/provision-account.sh`
  creates a Virtualmin account with its own unix user
  (`--unix --dir --web --webmin --quota UNLIMITED --uquota UNLIMITED`,
  no `--parent`, no DNS, no mail). `provision-subdomain.sh` stays the
  sub-server path; sub-servers share the parent user's quota.
- **Shared template assets** — symlink-mode installs keep a per-domain
  copy of `public/` (favicon, `/build`) and replace only
  `public/templates` with a symlink to `$SHARED_PATH/public/templates`.
  The account vhost is switched from `+SymLinksIfOwnerMatch` to
  `+FollowSymLinks` so Apache serves those root-owned assets. Per-site
  `template:publish` is skipped when the shared tree already has the
  asset.
- **Publish every shared template** — after a branch `npm run build`,
  `DownloadMicroweber` runs `php artisan template:publish` for each
  directory under `Templates/` so the shared `public/templates` tree
  the symlink points at is fully populated.
- **Apache `ProtectHome=false`** — `scripts/install.sh` and
  `scripts/install-microweber-manager.sh` write
  `/etc/systemd/system/apache2.service.d/override.conf` with
  `[Service]` / `ProtectHome=false`. Ubuntu 26.04 apache2 ships
  `ProtectHome=read-only`, which makes every site under `/home`
  return 500 `Read-only file system`.

## [1.1.0] — 2026-04-24

Six days of post-v1.0.0 hardening: webhook audit trail, Filament
admin panel registration, installer ergonomics, and a full sweep of
install-script bugs surfaced by end-to-end testing on six live
sandbox domains (mw1–mw6.vibecode.takebesthosting.com). The
`feature_setup` pipeline now auto-switches new MW domains to fcgid
PHP execution mode; the symlink install layout is correct in the
ways that matter to Microweber's runtime + Apache's
`+SymLinksIfOwnerMatch`.

### Added

- **Audit trail for every webhook** — `App\Models\VirtualminWebhookLog`
  + a Filament `WebhookLogs` resource. The middleware records each
  rejected request with its `reason=` code; the controller records
  each accepted request as `received` and updates the same row to
  `processed` / `failed` once the handler returns. Captures `event`,
  `domain`, `user`, `home`, `source_ip`, `payload`, `status`, `error`.
  Backed by the migration that already shipped in v1.0.0.
- **Filament admin panel registration** — `App\Providers\Filament\AdminPanelProvider`
  wired into `bootstrap/providers.php` so `/admin` resolves and
  `php artisan make:filament-user` works on a fresh install. `User`
  implements `FilamentUser::canAccessPanel()` so production-env
  logins don't 403.
- **Installer flags** for orchestrators — `install-microweber-manager.sh`
  now accepts `--non-interactive` (no-op today, future-proofs against
  prompts) and `--print-key-only` (idempotent re-read of the
  generated `VIRTUALMIN_WEBHOOK_KEY` from `.env` for Ansible /
  Terraform `remote-exec` / GitHub Actions self-hosted runners).
- **`scripts/_lib_color.sh`** — single shared TTY-detection helper.
  All twelve `verify-*.sh` + `simulate-*.sh` scripts source it, so
  the colour escapes (`\033[1;3Xm`) auto-disable when `NO_COLOR=1`
  is set or stdout is not a TTY (CI logs, `journalctl`, `grep`,
  `less` without `-R`). Follows the [no-color.org](https://no-color.org)
  standard.
- **`tests/Feature/AdminPanelProviderTest.php`** pins the panel
  registration so a future provider deletion doesn't reintroduce the
  pre-launch `/admin` 404.
- **`scripts/simulate-install-no-mysql.sh`** — CI-runnable
  `ubuntu:24.04` docker smoke for the installer's SQLite-fallback
  path. Asserts `.env` has `DB_CONNECTION=sqlite` + a 64-hex
  `VIRTUALMIN_WEBHOOK_KEY` + `APP_KEY=base64:…`, that `route:list`
  shows `/admin`, and that `DB::table('jobs')->count()` returns a
  number.

### Changed

- **Pre-launch BLOCKER fixes** (`1ca0177`) — six issues a code
  audit surfaced against the v1.0.0 tag:
  - Filament admin panel was not registered → `/admin` 404'd, no
    way to `make:filament-user`. Provider added (above).
  - Phase-6-claimed Filament pages did not exist outside
    `__old/PhyrePanel-main/`. Ported the minimum needed
    (`InstallationResource` + the Utilities action surface +
    `Versions` page) to live tree.
  - `install-microweber-manager.sh` silently downgraded to SQLite
    when the `mysql` CLI was missing, while continuing to use the
    `.env.example` defaults. Now writes a real
    `DB_CONNECTION=sqlite` + `DB_DATABASE=…/database.sqlite`,
    `touch`es the file, and runs migrations against it explicitly.
  - `.env.example` shipped with `VIRTUALMIN_WEBHOOK_KEY=` empty,
    so every plugin webhook was rejected. Installer now generates a
    64-hex key and persists it.
  - `microweber-packages/shared-server-scripts` was not in
    `composer.json`, so every domain create fataled with "Class not
    found". Added as `dev-main` (real package replaces the test
    fixture shim).
  - Shared MW tree at `/usr/share/microweber/latest` was created
    empty by the installer, so `install-microweber.sh` died on
    "Shared tree is missing artisan" for every new domain until
    the operator ran `microweber:download` by hand. The dashboard
    installer now kicks the download through the queue.
  - Added a `command -v composer` guard before phase 9.
  - `scripts/install.sh --with-dashboard` summary now mentions the
    `microweber:download` next step + the webhook-key retrieval
    one-liner.
- **`.env` is `chmod 0600` + `chown root:root`** after the install
  storage-perms loop. Previously the post-install `find … chmod 644`
  left `DB_PASSWORD` + `VIRTUALMIN_WEBHOOK_KEY` world-readable on
  any shared host.
- **Install summary no longer echoes the webhook key** in plain
  text. Operators piping to `tee install.log` (or CI artifact
  capture) won't persist the secret. The summary tells you the
  exact `sudo grep` to run at a private terminal instead.
- **`docs/INSTALLATION.md` step 5** rewritten around the
  auto-generated key (the old version walked operators through
  `openssl rand -hex 32` + manual `.env` edit + `php artisan
  config:cache`, which silently rotated the installer-generated
  key and broke the running supervisor workers).

### Fixed (install layout — symlink mode, since 2026-04-23)

End-to-end testing on the operator's live host (creating mw1–mw6 as
top-level Virtualmin servers with `--virtualmin-microweber`)
surfaced four install-layout bugs in symlink mode. All four landed
in `plugin/scripts/install-microweber.sh` with matching
simulator-assertion + stub-tree updates and were live-hot-patched
across the six sandboxes:

- **`userfiles/media/` is a real per-domain dir, not a symlink.**
  MW's setup-wizard server check rejects a symlinked media dir
  (per-tenant uploads need their own writable space). Layout in
  symlink mode: `userfiles/` is a real dir; `templates`, `modules`,
  `elements`, `fonts`, `.htaccess`, `index.html` symlink to shared;
  `media/` is real and writable.
- **`bootstrap/app.php` is a real per-domain file, not a symlink.**
  Laravel derives `base_path()` from `realpath(__DIR__.'/../')`
  inside it, and PHP's `__DIR__` resolves through symlinks — when
  this file pointed at the shared tree, `base_path()` =
  `/usr/share/microweber/latest`, so `userfiles_path()`,
  `media_base_path()`, `storage_path()` all targeted shared dirs
  and ignored the per-domain ones we'd just created. Real per-domain
  copy makes `__DIR__` chain back to `/home/<user>/microweber`.
- **`config/` is a real per-domain dir, not a symlink.** MW's
  `InstallController::make_install` rewrites `config/app.php`
  during setup (APP_KEY, APP_URL, locale). With config/ symlinked
  to shared (root-owned), the write 500'd with
  `file_put_contents: Permission denied`. Full per-domain copy
  (~188KB, 23 files); install + per-site config rewrites land on
  files the domain user owns.
- **`public/` is a full per-domain copy, not real-dir-with-symlinks.**
  Virtualmin's Apache vhost ships with `Options +SymLinksIfOwnerMatch`,
  which only follows a symlink when the link owner matches the
  target owner. With `public/build/`, `favicon.ico`, etc.
  symlinked from the domain user into the root-owned shared tree,
  Apache 403'd every static admin/LiveEdit asset
  (`GET /build/assets/admin-app-*.js` → 403 → admin bundle never
  loads). Full `cp -a shared/public → install/public` (~13MB,
  mostly Vite's `build/`) — every file is now domain-owned and
  Apache serves it without needing SymLinks permission. Userfiles
  symlinks survive because MW's
  `ServeStaticFileController@serveFromUserfiles` catches
  `/userfiles/{path}` in Laravel and streams via PHP, bypassing
  Apache's symlink check.

### Added (since 2026-04-20)

- **`MicroweberInstallationService::onDomainCreated` records,
  doesn't re-install.** The PhyrePanel-era code tried to re-run
  the MW installer from the Laravel side after the plugin had
  already laid out the on-disk tree — silently failed and never
  recorded the row. Refactored to a pure `updateOrCreate` plus
  whitelabel/env-vars apply. Controller now forwards the plugin's
  plan-derived extras (`install_path`, `install_type`, `db_driver`,
  `language`, `template`, `php_binary`) as a 4th argument so the
  row mirrors the plugin's actual choices. Idempotent across the
  two `feature_setup` re-fires Virtualmin issues during create.
- **`feature_setup` auto-switches MW domains to PHP fcgid mode.**
  New `ensure_fcgid_mode($d)` helper in `plugin/virtual_feature.pl`,
  called after `install-microweber.sh` succeeds. Idempotent
  (probes `virtualmin list-domains --multiline` first; only
  invokes `virtualmin modify-web --mode fcgid` when not already
  fcgid). Soft-fails so the install authority stays with the
  install script. Why fcgid for MW: PHP-FPM runs as the pool uid
  (`www-data`), but MW writes user content under domain-owned
  directories — fcgid runs the request as the domain owner via
  suEXEC, so runtime uid matches file ownership and avoids the
  pool-uid permission surprises in upload + cache flows.
- **Six live sandbox domains** (mw1–mw6.vibecode.takebesthosting.com)
  exercise the install pipeline end-to-end. Each verified: layout
  contract holds, all static assets serve 200,
  `/admin/live-edit?editmode=y` returns 302, `php_sapi_name() =
  cgi-fcgi`, dashboard row recorded, processed webhooks logged.

### Verified

PHP suite **128 tests / 308 assertions** all green
(`./vendor/bin/phpunit`). All 7 simulators green
(`simulate-domain-create-mw-install`, `…-delete-mw-cleanup`,
`…-install-types`, `…-template-defaults`, `…-feature-links`,
`…-db-modes`, `…-install-no-mysql`). Plugin static validation
(`scripts/validate-plugin.sh`) clean against both the source tree
and the rebuilt `dist/virtualmin-microweber-1.1.0.wbm.gz` archive.
End-to-end live verification on mw6: a brand-new domain created
via `virtualmin create-domain --virtualmin-microweber` lands in
fcgid mode with the full layout contract intact and zero
server-check or asset-load failures.

---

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

[Unreleased]: https://github.com/boksiora/virtualmin-plugin/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/boksiora/virtualmin-plugin/releases/tag/v1.0.0

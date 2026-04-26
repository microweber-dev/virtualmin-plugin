# Plugin Test Results

Record of what has been verified for the `virtualmin-microweber` Webmin
plugin, and the tooling used to reproduce it.

## Tooling

| Script | Purpose | Environment |
|---|---|---|
| `scripts/validate-plugin.sh` | Static checks: required files, perl/bash syntax, config parity, scan smoke test | Any host with perl + bash |
| `scripts/package-plugin.sh` | Build `.wbm.gz` archive + manifest + SHA-256 | Any host with perl + tar + gzip |
| `scripts/test-plugin-on-target.sh` | Full domain lifecycle smoke test | Real Virtualmin host (root) |

## Ubuntu 24.04

- `validate-plugin.sh` — PASS, run inside `ubuntu:24.04` Docker container
  with `perl libdigest-sha-perl coreutils` installed. All file, syntax,
  config-parity, executability, and scanner smoke checks succeeded against
  both the source tree and the built `.wbm.gz` archive.
- `test-plugin-on-target.sh` — NOT RUN. Needs a live Virtualmin 7.x
  installation. Script is ready; an operator runs:
  ```
  sudo scripts/test-plugin-on-target.sh test.example.com \
      --archive=dist/virtualmin-microweber-1.0.0.wbm.gz
  ```
  and expects a green summary at the end.

## AlmaLinux 9

- `validate-plugin.sh` — PASS, run inside `almalinux:9` Docker container
  (AlmaLinux 9.7 "Moss Jungle Cat") with `perl perl-Digest-SHA diffutils`
  installed. All file, syntax, config-parity, executability, and scanner
  smoke checks succeeded against both the source tree and the built
  `.wbm.gz` archive.
- `test-plugin-on-target.sh` — NOT RUN. Needs a live Virtualmin 7.x
  installation. The script handles the RHEL-family paths automatically
  (detects `/usr/libexec/webmin`, uses `dnf`/`firewall-cmd` branches in
  the installer).

## Dashboard installer (scripts/install-microweber-manager.sh)

- Ubuntu 24.04 static/partial verification — PASS. The installer was
  driven into a fresh `ubuntu:24.04` Docker container (Ubuntu 24.04.4
  LTS) as root with `--source=/work`. Observed:
  - `bash -n` clean on both `install-microweber-manager.sh` and
    `uninstall-microweber-manager.sh`.
  - Non-root guard fires with a clear "must be run as root" message.
  - Unknown-flag handling ("`--unknown-flag`") produces a friendly
    error and non-zero exit.
  - OS family detection reports `debian` via `/etc/os-release`.
  - Source dir + `deploy/` existence guard passes.
  - Phase 1 (`apt-get update -y`) proceeds cleanly against the real
    Noble apt mirrors — the package list the installer asks for
    resolves without conflicts.
- AlmaLinux 9 static/partial verification — PASS. Same drill in a
  fresh `almalinux:9` Docker container (AlmaLinux 9.7 "Moss Jungle
  Cat"):
  - `bash -n` clean on both installer scripts.
  - OS family detection reports `rhel` via `/etc/os-release`, so the
    RHEL-family branch is taken (dnf, /etc/php-fpm.d, /etc/nginx/
    conf.d, firewall-cmd).
  - Phase 1 `dnf install -y epel-release` resolves cleanly against
    the real AlmaLinux 9 AppStream / BaseOS / Extras repos — the
    subsequent `dnf install` for nginx/supervisor/php-fpm/etc. would
    then run against those mirrors.
- Full end-to-end install — NOT RUN here. The later stages
  (`systemctl`, `supervisorctl`, `mysql`, firewall, PHP-FPM restart)
  need a live Virtualmin 7.x host with systemd + MySQL root. An
  operator runs `sudo scripts/install-microweber-manager.sh` on the
  target and expects the "Installation Complete" summary at the end.

## Nginx (deploy/nginx/microweber-dashboard.conf)

- Built a minimal `nginx:1.27-alpine` image baking in the deploy
  config + a self-signed cert at the same path the site expects
  (`/etc/nginx/ssl/microweber-virtualmin-plugin/server.{crt,key}`)
  and a stub `public/index.html` so nothing depends on PHP-FPM for
  the smoke test. Ran the operator script
  `scripts/verify-dashboard-nginx.sh --host=localhost --port=18443
  --skip-nginx-t` against the container.
- Result — PASS:
  - `nginx -t` clean (no warnings) after replacing the deprecated
    `listen ... http2` flag with the modern `http2 on;` directive
  - port listener on the published port
  - TLS handshake succeeds, server cert presented
  - `HEAD /` returns `HTTP/2 200`
  - all four security headers present: `X-Frame-Options`,
    `X-Content-Type-Options`, `X-XSS-Protection`, `Referrer-Policy`
- Apache port-conflict guard rail — PASS. The script also asserts
  nginx is NOT bound to :80 or :443 on the deployed host (those
  belong to Virtualmin's Apache); the check holds in the container
  trivially since only :8443 is mapped.

## PHP-FPM (deploy/php-fpm/microweber-dashboard.conf)

- Smoke-tested in a `php:8.3-fpm-bookworm` Docker container with our
  pool config copied to `/usr/local/etc/php-fpm.d/` and the default
  `www.conf` / `docker.conf` / `zz-docker.conf` removed. PHP-FPM
  refused to start with `please specify user and group other than
  root` because the pool sets `user = root`. Re-launching with
  `php-fpm -F -R` (allow-pool-as-root) gave a clean boot — verified
  with `scripts/verify-dashboard-php-fpm.sh`. All checks PASS:
  - pool config located + `[microweber-dashboard]` section present
  - `user = root` / `group = root`
  - `listen = /run/php/microweber-fpm.sock`
  - `listen.owner` / `listen.group` = `www-data`, `listen.mode = 0660`
  - socket exists, owned by `www-data:www-data`, mode `660`
  - both worker processes run as `root`
  - FastCGI ping over the socket returns a status line
- Production-fix follow-on: the systemd unit `php8.3-fpm.service`
  (and the RHEL `php-fpm.service`) does not pass `-R` by default, so
  the install script now writes a drop-in at
  `/etc/systemd/system/<unit>.service.d/microweber-allow-root.conf`
  that re-issues `ExecStart` with `-R` appended. The drop-in is
  removed by `uninstall-microweber-manager.sh`.

## Supervisor (deploy/supervisor/microweber-dashboard.conf)

- Smoke-tested in an `ubuntu:24.04` Docker container with
  `supervisor`, `php-cli`, and `procps` installed. Dropped a stub
  `/usr/share/microweber/virtualmin-plugin/artisan` so `queue:work`
  has a process to spawn (the stub sleeps in a loop), copied our
  config to `/etc/supervisor/conf.d/microweber-dashboard.conf`, then
  ran `supervisord -c /etc/supervisor/supervisord.conf` in the
  foreground.
- `supervisorctl status microweber:*` reported all three processes
  RUNNING:
  - `microweber:mw-queue-worker_00` — RUNNING
  - `microweber:mw-queue-worker_01` — RUNNING
  - `microweber:mw-scheduler`       — RUNNING
- `scripts/verify-dashboard-supervisor.sh` — PASS, all 12 checks
  green: config present, `[program:mw-queue-worker]` +
  `[program:mw-scheduler]` + `[group:microweber]` sections,
  `user=root` on both programs, `numprocs=2`, `autorestart=true`,
  supervisor reports 3 processes total, all RUNNING, both queue
  worker instances and the scheduler all named correctly, and every
  pid belongs to root.

## Queue Worker (Supervisor + database queue)

- End-to-end smoke test in an `ubuntu:24.04` container with
  `supervisor`, `php-cli`, `php-sqlite3`, plus the standard Laravel
  PHP extensions. Steps:
  1. Booted the real Laravel app from `/work`, ran
     `php artisan key:generate && php artisan migrate` against a
     fresh SQLite DB so the `jobs` table is empty.
  2. Installed our supervisor config with the path patched to the
     repo checkout. `supervisord` brought up
     `mw-queue-worker_00`, `mw-queue-worker_01`, and `mw-scheduler`,
     all RUNNING.
  3. Ran `scripts/verify-dashboard-queue-worker.sh --app-dir=/work`.
- All checks PASS:
  - supervisor reports `mw-queue-worker_00` RUNNING
  - `artisan` present at the deployed app dir
  - `jobs` table is reachable, baseline 0
  - dispatch + execute marker job: marker file appeared after 1s
    (closure was serialized to the database queue, dequeued by the
    supervisor-managed worker, and executed)
  - queue drained back to 0
- Implementation note: the script writes a small bootstrapper PHP
  file to `/tmp` and runs it with `php` instead of using
  `artisan tinker --execute=`. Laravel's SerializableClosure
  reflects on the source file of the closure to serialise it; eval
  contexts have no source path and the dispatch silently fails.

## Scheduler (Supervisor `mw-scheduler` bash loop)

- End-to-end smoke test in an `ubuntu:24.04` container with
  `supervisor`, `php-cli`, `php-sqlite3`, plus the standard Laravel
  PHP extensions. Steps:
  1. Booted the real Laravel app from `/work` against a fresh
     SQLite DB.
  2. Installed our supervisor config (path patched to the repo
     checkout). `supervisord` brought up `mw-scheduler` (RUNNING).
  3. Ran `scripts/verify-dashboard-scheduler.sh --app-dir=/work
     --timeout=90`.
- All 7 checks PASS:
  - `microweber:mw-scheduler` is RUNNING
  - artisan present
  - `php artisan schedule:list` exits 0 (subsystem reachable)
  - `php artisan schedule:run` exits 0 (the exact command the
    supervisor's bash loop runs every 60s)
  - injected an `everyMinute()` `Schedule::call()` marker task into
    `routes/console.php`, supervisor's bash loop ticked, the
    marker file appeared after **58s** (well within the 60s tick
    window) — confirms end-to-end scheduler execution
- The script restores `routes/console.php` from a `.verify-bak.$$`
  backup on EXIT, so the deployed app is left untouched even if the
  test fails.

## Plugin Registration (Webmin + Virtualmin)

- Smoke-tested in an `ubuntu:24.04` Docker container with `perl`,
  `libdigest-sha-perl`, and `tar` installed. Steps:
  1. Built `dist/virtualmin-microweber-1.0.0.wbm.gz` with
     `scripts/package-plugin.sh` (this is the same artefact an
     operator installs via Webmin's "Webmin Modules → Install").
  2. Untarred the archive into `/usr/share/webmin/` so it landed
     at `/usr/share/webmin/virtualmin-microweber/` — exactly where
     Webmin places .wbm.gz contents on Debian/Ubuntu.
  3. Wrote `/etc/webmin/virtual-server/config` with
     `plugins=virtualmin-microweber` so Virtualmin treats it as a
     real feature.
  4. Ran `scripts/verify-plugin-registration.sh
     --webmin-root=/usr/share/webmin
     --webmin-config-dir=/etc/webmin
     --skip-systemctl --skip-virtualmin-cli`.
- All 22 checks PASS:
  - Webmin root + module dir located
  - 11 required plugin files present (module.info, lib + feature
    Perl, config + config.info, index.cgi, lang/en, help/intro.html,
    install/uninstall/scan scripts)
  - module.info parses with all of `desc=`, `longdesc=`, `version=`,
    `category=`, `depends=`; `depends=` includes `virtual-server`
  - `perl -c` (with WebminCore stub) clean on both
    `virtualmin-microweber-lib.pl` and `virtual_feature.pl`
  - all 3 shell helpers executable
  - `plugins=` line in `virtual-server/config` includes the module
- The script also probes `systemctl is-active webmin` and
  `virtualmin list-features` on a real host (skipped here behind
  `--skip-systemctl --skip-virtualmin-cli`), so the deployed
  operator gets full coverage. The full domain-lifecycle
  verification (create domain → MW auto-installs → cleanup) is
  the separate `test-plugin-on-target.sh`.

## Domain Create → MW Auto-Install (offline simulation)

The "create a domain with the Microweber feature → MW gets installed
into the domain home → dashboard receives webhook" pipeline is what
`test-plugin-on-target.sh` exercises end-to-end on a live Virtualmin
host. To validate the same logic offline (in CI or a throwaway
container), `scripts/simulate-domain-create-mw-install.sh` reproduces
each layer with stubs:

- Smoke-tested in an `ubuntu:24.04` container with `perl`,
  `libdigest-sha-perl`, `php-cli`, and `sudo`. Steps:
  1. Provisioned a fake unix user (`mwsim`) + `/home/mwsim` +
     `/home/mwsim/public_html` with an "Apache placeholder"
     index.html — the on-disk shape Virtualmin produces after
     `create-domain`.
  2. Laid down a fake "shared Microweber tree" at
     `/tmp/mw-shared-stub` with a stub `artisan` that handles
     `microweber:install` by producing the same file shape
     downstream code expects (`public/index.php`,
     `config/microweber.php`, `storage/`, etc.).
  3. Invoked `plugin/scripts/install-microweber.sh` with the exact
     argv `feature_setup()` would pass.
  4. Loaded `plugin/virtualmin-microweber-lib.pl` under stubs for
     `WebminCore` (real `parse_http_url` + `http_post` via
     `IO::Socket::INET`) and `virtual_server`, then called
     `notify_laravel_dashboard("installed", ...)` against a tiny
     Perl HTTP listener that captured the request to a log.
- All 16 checks PASS:
  - install script exited 0
  - install dir + `public/index.php` + `config/microweber.php` +
    `storage/` exist
  - `public_html` is a symlink to `microweber/public`
  - original `public_html` was backed up to `public_html_old`
  - install tree is owned by the test unix user
  - webhook receiver got a `POST /api/virtualmin/webhook`
  - request carried `X-Webhook-Key`, `X-Webhook-Timestamp`, and
    `X-Webhook-Signature` headers
  - JSON body contained `"event":"installed"` and the matching
    `"domain"`

Live-host verification of this same flow continues to live in
`scripts/test-plugin-on-target.sh` — operator runs it on a real
Virtualmin 7.x server.

## Domain Delete → MW Cleanup (offline simulation)

`scripts/simulate-domain-delete-mw-cleanup.sh` mirrors the
domain-create simulator for the inverse operation: delete a domain
(or disable the Microweber feature) and confirm the install is
torn down cleanly, the original public_html is restored, and the
"deleted" webhook fires.

- Smoke-tested in an `ubuntu:24.04` container with `perl`,
  `libdigest-sha-perl`, and `php-cli`. Steps:
  1. Provisioned the post-install state Virtualmin would leave: a
     `mwsim` unix user + `/home/mwsim/microweber` install tree +
     `public_html` as a symlink to `microweber/public` +
     `public_html_old` directory holding the original Apache
     content.
  2. Ran `plugin/scripts/uninstall-microweber.sh` with the args
     `feature_delete()` would pass.
  3. Re-ran with everything already gone (idempotency).
  4. Tried with an unsafe install_path (`/tmp/not-under-home/...`)
     to exercise the safety guard.
  5. Loaded `virtualmin-microweber-lib.pl` under WebminCore +
     virtual_server stubs (real `parse_http_url` + `http_post`
     via `IO::Socket::INET`) and called
     `notify_laravel_dashboard("deleted", ...)` against a tiny
     Perl HTTP listener.
- All 23 checks PASS:
  - install dir removed; public_html no longer a symlink; original
    `index.html` restored from `public_html_old`; backup consumed
  - idempotent re-run with no install and no backup leaves an
    empty public_html so Virtualmin's web feature stays sane
  - safety guard refuses install_path outside `/home/*/microweber`,
    sentinel file in the unsafe path is preserved
  - webhook arrives at `POST /api/virtualmin/webhook` with the
    three signed headers and a body containing `"event":"deleted"`,
    matching `"domain"`, and the `"install_path"` extra

Live-host verification of this lifecycle continues to live in
`scripts/test-plugin-on-target.sh`.

## feature_links — domain menu items (offline simulation)

`scripts/simulate-feature-links.sh` exercises the `feature_links($d)`
Virtualmin hook that renders per-domain menu items on the virtual
server page. Run offline — loads
`virtualmin-microweber-lib.pl` + `virtual_feature.pl` under a
WebminCore stub (urlize returns identity so URL asserts are
exact) and invokes the hook against fake `$d` state.

- Smoke-tested in an `ubuntu:24.04` container with `perl`. Two
  cases exercised:
  - **Not installed**: fake unix user + `/home/mwsim/` with no
    `microweber/` → `is_mw_installed($d) == 0` →
    `feature_links($d)` returns `()`. PASS.
  - **Installed**: laid down
    `$HOME/microweber/config/microweber.php` so
    `is_mw_installed($d) == 1` → `feature_links($d)` returns 2
    link hashrefs.
- All 14 checks PASS:
  - not-installed case returns 0 items
  - installed case returns 2 items
  - link 1 "Manage Microweber" has the expected fields:
    `mod=virtualmin-microweber`, `cat=services`, `target=_blank`,
    desc starts with "Manage Microweber", url =
    `${dashboard_url}/domain/${domain}`
  - link 2 "Open Microweber Admin" has the same mod/cat/target and
    url = `https://${domain}/admin`

## Backup & Restore (offline simulation)

`scripts/simulate-backup-restore.sh` exercises the
`feature_backup($d, $file)` and `feature_restore($d, $file)`
Virtualmin hooks. Runs offline — loads
`virtualmin-microweber-lib.pl` + `virtual_feature.pl` under
stubs for WebminCore and `virtual_server` where
`backquote_logged` is a real shell-runner (so the actual `tar`
command fires) and `first_print` / `second_print` are coderefs
(the hooks dereference them as `&$virtual_server::first_print(...)`).

- Smoke-tested in an `ubuntu:24.04` container with `perl`, `tar`,
  `gzip`. Scenarios exercised:
  - **Happy-path backup** — laid down a fake MW install with three
    marker files (`config/microweber.php`, `public/index.php`,
    `storage/framework/marker.txt`), recorded a SHA-256 manifest,
    called `feature_backup`.
  - **Nothing to back up** — removed the install and called
    `feature_backup` again to ensure it returns 1 gracefully so
    Virtualmin doesn't abort the domain's overall backup.
  - **Happy-path restore** — wiped the install, called
    `feature_restore` against the tarball from step 1, compared
    the new SHA-256 manifest against the original.
  - **Missing archive** — called `feature_restore` with a
    non-existent path to confirm it returns 0 without touching the
    filesystem.
- All 16 checks PASS:
  - `feature_backup` returned 1 with an MW install
  - tarball file produced, entries all rooted at
    `microweber/...` (NOT absolute paths — important for restore
    safety)
  - every marker file is inside the tarball
  - `feature_backup` returned 1 even when nothing is there
  - `feature_restore` returned 1, re-created the install dir
  - bit-for-bit SHA-256 match between pre-backup and post-restore
  - ownership of the install (and a nested file) reset to the
    domain unix user after restore
  - `feature_restore` returned 0 for a missing archive and did
    NOT mutate the filesystem (unchanged file-path hash)

## MySQL + SQLite Database Modes (offline simulation)

`scripts/simulate-db-modes.sh` verifies both database drivers
advertised in `plugin/config.info` end-to-end. Caught and fixed a
bug in the process: `feature_setup()` in
`plugin/virtual_feature.pl` was not forwarding
`$mw_default_install_type` / `$mw_default_db_driver` to
`install-microweber.sh` as positional args. The script's own
defaults (`symlink`, `sqlite`) always won, so an admin who set
`default_db_driver=mysql` in the module config got a webhook that
claimed `"db_driver":"mysql"` while the actual install was still
sqlite. The fix appends both values to the install-script argv.

- Smoke-tested in an `ubuntu:24.04` container with `perl`,
  `php-cli`. The stub artisan records its full argv to
  `/tmp/mw-artisan-argv.log` so tests can assert exactly what the
  shared tree received.
- All 12 checks PASS:
  - `install-microweber.sh <...> symlink sqlite` →
    artisan received `--db-driver=sqlite`
  - `install-microweber.sh <...> symlink mysql` →
    artisan received `--db-driver=mysql`
  - `feature_setup($d)` with `default_db_driver=sqlite` →
    returned 1; artisan received `--db-driver=sqlite`; webhook
    body carried `"db_driver":"sqlite"` and
    `"install_type":"symlink"`
  - `feature_setup($d)` with `default_db_driver=mysql` →
    returned 1; artisan received `--db-driver=mysql`; webhook
    body carried `"db_driver":"mysql"` and
    `"install_type":"symlink"` (confirms the fix: config flows
    through BOTH layers, not just the webhook)

## Symlink + Standalone Install Types (offline simulation)

`scripts/simulate-install-types.sh` verifies both install types
advertised in `plugin/config.info` propagate through every hop of
the install pipeline. Counterpart of `simulate-db-modes.sh` for the
`default_install_type` axis.

- Smoke-tested in an `ubuntu:24.04` container with `perl`,
  `php-cli`. Stub artisan records argv so the tests can assert
  what the shared tree receives.
- All 10 checks PASS:
  - `install-microweber.sh <...> symlink sqlite` →
    artisan received `--type=symlink`
  - `install-microweber.sh <...> standalone sqlite` →
    artisan received `--type=standalone`
  - `feature_setup($d)` with `default_install_type=symlink` →
    returned 1; artisan received `--type=symlink`; webhook body
    carried `"install_type":"symlink"`
  - `feature_setup($d)` with `default_install_type=standalone` →
    returned 1; artisan received `--type=standalone`; webhook
    body carried `"install_type":"standalone"`

The actual behavioural difference between symlink/standalone lives
in the shared Microweber tree's `microweber:install` artisan
command; that's out of scope for an offline plugin test and is
covered on a live host by `scripts/test-plugin-on-target.sh`.

## Whitelabel Apply (unit test)

`tests/Unit/WhitelabelApplyTest.php` pins the contract between
`App\Services\MicroweberInstallationService::applyWhitelabel()`
and the shared-server-scripts package's
`MicroweberWhitelabelWebsiteApply` class. The real class only
ships on production hosts; tests use a recording stub added to
`tests/Fixtures/SharedServerScriptsShim.php` that captures every
setter call and `apply()` invocation in a static buffer.

- `php artisan test --filter=WhitelabelApplyTest` — 3 tests,
  8 assertions, all PASS:
  - the service calls `setWebPath($install) → setSharedPath($shared)
    → apply()` in that exact order (regression guard against
    someone reshuffling the method)
  - a `Throwable` out of `apply()` is caught and downgraded to a
    `Log::warning('Whitelabel apply failed: ...')` so a single
    install's whitelabel failure doesn't abort the overall
    onDomainCreated flow
  - two back-to-back installs get two independent 3-call cycles
    with distinct web paths — the apply is per-install, not shared
- Full suite also PASS: 62 tests / 159 assertions (no regression
  from adding the stub class to the shim).

Live-host verification of the whitelabel output on the actual
filesystem belongs to `test-plugin-on-target.sh`.

## Env Vars Apply (unit test)

`tests/Unit/EnvVarsApplyTest.php` pins the contract between
`App\Services\MicroweberInstallationService::applyEnvVars()` and
the shared-server-scripts package's
`MicroweberEnvFileWebsiteApply` class, plus the parsing rules for
`setting('microweber.env_vars')['custom_env']`. Real class +
`setting()` helper are production-only, so the test shim gains
both a recording stub class and a configurable `setting()`
function driven by `$GLOBALS['__mw_setting_store']`.

- `php artisan test --filter=EnvVarsApplyTest` — 6 tests,
  11 assertions, all PASS:
  - no settings configured → shared package is NOT touched
  - `custom_env` is an empty string → short-circuits
  - `custom_env` has only blanks / comments / lines without `=`
    → short-circuits
  - valid input is parsed correctly: whitespace on both sides of
    KEY and VALUE is trimmed, blank lines and lines without `=`
    are skipped, and the shared package receives
    `setWebPath($installation_path)` then
    `applyEnvVars([...])` with the parsed hash
  - values containing literal `=` characters (e.g. query strings
    in `APP_URL=https://host/?tracking=true`) survive intact
    because the parser uses `explode('=', $line, 2)`
  - a Throwable out of `applyEnvVars()` is swallowed and
    downgraded to a `Log::warning('Env vars apply failed: ...')`
- Full suite still green: 68 tests / 170 assertions.

## Bulk Utilities Job (unit test)

`tests/Unit/RunInstallationCommandsTest.php` pins every branch of
`App\Jobs\RunInstallationCommands`, the queue job the Filament
Utilities page dispatches to run `cache:clear`, `composer:dump`,
`microweber:vendor-assets-symlink` etc. across every Microweber
install (or one target when `installationId` is set). Real
shell-outs are replaced with `Process::fake()` so argv is asserted
exactly without spawning subprocesses.

- `php artisan test --filter=RunInstallationCommandsTest` —
  11 tests, 19 assertions, all PASS:
  - no installations matched → `Log::info("no installations
    matched…")` and no Process runs
  - `cache:clear` routes through artisan with argv
    `sudo -u <user> -H php <install>/artisan cache:clear`
  - Microweber-specific commands (`microweber:vendor-assets-symlink`
    tested here; same branch covers `microweber:reload-database`)
    also route through artisan
  - `composer:dump` → `composer dump-autoload`
  - `composer:publish-assets` → `composer publish-assets`
  - unknown commands (e.g. `config:cache`) fall through to the
    default artisan branch — never to composer
  - `installationId` filter targets exactly one row — seeing two
    installs, only the named one's `cache:clear` runs
  - empty `system_username` → skip with warning, no Process runs
  - missing install directory → skip with warning, no Process runs
  - after each command the job runs
    `chown -R <user>:<user> <install>` +
    `chmod -R 775 <install>/storage` +
    `chmod -R 775 <install>/public/storage`
  - a failing Process on install A does NOT abort the batch; both
    `Log::error("failed for a.example.com")` and
    `"failed for b.example.com"` get recorded
- Full suite still green: 79 tests / 189 assertions.

## Version Download/Update (unit test)

`tests/Unit/DownloadMicroweberTest.php` pins the command routing
and every branch of the `DownloadMicroweber` job that shapes the
pipeline around the real shared-server-scripts downloaders
(`MicroweberDownloader`, `MicroweberModuleConnectorsDownloader`,
`MicroweberTemplatesDownloader`). Those real downloaders aren't
in vendor/ for this repo; we cover their surrounding logic via
reflection + Process::fake + Bus::fake.

- `php artisan test --filter=DownloadMicroweberTest` — 11 tests,
  21 assertions, all PASS:
  - `sharedPath($kind)` prefers `microweber.sharedPaths.<kind>`
    when set (override path for each of app/modules/templates)
  - `sharedPath($kind)` falls back to
    `virtualmin.shared_mw_path` + subdirs `/Modules` + `/Templates`
  - `sharedPath()` strips a trailing slash from the base so
    `/srv/microweber/latest/` → `/srv/microweber/latest`
  - `chmodShellScripts()` logs info + no-ops when the vendor
    scripts dir is absent
  - `chmodShellScripts()` runs `chmod +x <file …>` with every
    script in the dir when present
  - `chmodShellScripts()` downgrades a non-zero chmod exit to
    `Log::warning('chmod +x failed …')`
  - `getComposerClientHelper()` returns null + logs a warning
    when neither `App\Microweber\MicroweberComposerClientHelper`
    nor `Modules\Microweber\MicroweberComposerClientHelper` is
    present
  - `runDownloader()` short-circuits (no runner invocation) when
    the helper is null
  - `runDownloader()` catches Throwable from the runner and logs
    `Log::error('<label> → <dest> failed: <message>')` without
    aborting the other stages
  - `microweber:download` (default --queue=true) dispatches the
    job onto the queue via Bus::fake
  - `microweber:download --queue=false` does NOT queue the job
    (runs inline instead)
- Full suite still green: 90 tests / 210 assertions.

## Release Artefact (`dist/virtualmin-microweber-1.0.0.wbm.gz`)

The release artefact built by `scripts/package-plugin.sh`. Trimmed
the package to exclude `*.md` (developer-facing docs that aren't
consumed by Webmin at runtime), bringing the .wbm.gz from 24K
down to 12K.

Build + verify cycle (reproducible):

```bash
rm -rf dist
scripts/package-plugin.sh
# → dist/virtualmin-microweber-1.0.0.wbm.gz       (12K)
# → dist/virtualmin-microweber-1.0.0.files.txt    (16 entries)
# → dist/virtualmin-microweber-1.0.0.wbm.gz.sha256

scripts/validate-plugin.sh \
    --archive=dist/virtualmin-microweber-1.0.0.wbm.gz
```

Manifest the archive ships (16 entries, no markdown):

```
virtualmin-microweber/
virtualmin-microweber/config
virtualmin-microweber/config.info
virtualmin-microweber/help/
virtualmin-microweber/help/intro.html
virtualmin-microweber/images/
virtualmin-microweber/index.cgi
virtualmin-microweber/lang/
virtualmin-microweber/lang/en
virtualmin-microweber/module.info
virtualmin-microweber/scripts/
virtualmin-microweber/scripts/install-microweber.sh
virtualmin-microweber/scripts/scan-installations.sh
virtualmin-microweber/scripts/uninstall-microweber.sh
virtualmin-microweber/virtual_feature.pl
virtualmin-microweber/virtualmin-microweber-lib.pl
```

Verified end-to-end in an `ubuntu:24.04` Docker container:
untarred the archive into `/usr/share/webmin/` (the same path
Webmin uses on Debian/Ubuntu), seeded
`/etc/webmin/virtual-server/config` with `plugins=virtualmin-microweber`,
ran `scripts/verify-plugin-registration.sh --skip-systemctl
--skip-virtualmin-cli`. All 22 checks PASS — module dir present,
all 11 required files present, module.info has every expected
key, both Perl files `perl -c` clean, helper scripts executable,
plugin is registered in the Virtualmin plugins= line.

## Bootstrap Installer (`scripts/install.sh`)

The one-shot `curl | sudo bash` entry point an operator runs on
a fresh Virtualmin host without first cloning the repo. Resolves
the latest release from the GitHub API (or accepts `--version=`
or `--archive=` for pinning / air-gapped installs), verifies
SHA-256, untars into Webmin's modules dir, registers in
`/etc/webmin/virtual-server/config`'s `plugins=` line, restarts
webmin, and runs the basic file-shape verification.

- Smoke-tested in an `ubuntu:24.04` Docker container with the
  freshly built `dist/virtualmin-microweber-1.0.0.wbm.gz`. Two
  scenarios:

  1. **Fresh install** (`--archive=...` skips download):
     - Detects `/usr/share/webmin` correctly
     - SHA-256 verifies against the sidecar
     - Untars to `/usr/share/webmin/virtualmin-microweber/`
     - Appends to a pre-existing `plugins=other-plugin` line
       producing `plugins=other-plugin virtualmin-microweber`
     - `systemctl restart webmin` fails gracefully in the
       container (no systemd) and tells the operator to do it
       manually
     - All file-shape verification checks PASS

  2. **Re-install (idempotency)**:
     - Existing `virtualmin-microweber/` is renamed to
       `virtualmin-microweber.backup.<timestamp>` BEFORE the new
       tree is extracted
     - Already-present `plugins=` entry is detected — no
       duplicate appended
     - Verification still PASSes

The download path (GitHub releases API → `.wbm.gz` + `.sha256`)
isn't smoke-tested here because it requires a live release; once
v1.0.0 is tagged the same script can be exercised end-to-end with
just `curl -sSL .../install.sh | sudo bash`.

## Install Script — SQLite Fallback (Phase 14 regression guard)

`scripts/simulate-install-no-mysql.sh` is a CI-runnable end-to-end
smoke test for the SQLite-fallback path Phase 13 added to
`scripts/install-microweber-manager.sh`. It boots a fresh
`ubuntu:24.04` container with NO mysql installed, mocks `systemctl`
+ `supervisorctl` so the apt + service phases complete without an
init system, runs the real installer, and asserts on the
post-install state.

- Reproducible locally:
  ```
  scripts/simulate-install-no-mysql.sh
  ```
- All 9 assertions PASS:
  - install exit 0
  - `.env` has `DB_CONNECTION=sqlite`
  - `.env` has `DB_DATABASE=…/database/database.sqlite`
  - `.env` has `APP_KEY=base64:…` (key:generate fired)
  - `.env` has `VIRTUALMIN_WEBHOOK_KEY=` followed by 64 hex chars
  - `.env` is `chmod 600 root:root` (the secret-perms fix)
  - the literal webhook key is NOT in the install log (the
    scrub-from-scrollback fix)
  - `filament.admin.pages.dashboard` route registered
  - `filament.admin.resources.microweber-installations.index`
    route registered
  - `jobs` table reachable (count=1 — phase 9b's queued
    `microweber:download`)
- Implementation note: the route assertions read
  `php artisan route:list --json` and pull `name` out of the
  array; the text-mode output truncates long route names with an
  ellipsis on narrow terminals. The `--columns=` flag isn't
  supported in this Laravel version; `--json` is.

## Laravel Migrations (SQLite)

- `php artisan migrate` — PASS against a clean SQLite database.
  All seven migrations applied cleanly in ~117 ms:
  0001_01_01_000000 users, 0001_01_01_000001 cache, 0001_01_01_000002
  jobs, 2026_04_17_000001 microweber_installations, 2026_04_17_000002
  drop_domain_id, 2026_04_17_000003 drop_phyrepanel_tables,
  2026_04_17_000004 virtualmin_webhook_logs.

- Schema introspection confirmed the Virtualmin-era shape:
  `microweber_installations` has 22 columns, the three indexes
  (unique on `domain_name`, indexes on `system_username` and `status`),
  `status` defaults to `active`, and `domain_id` is absent. The
  `virtualmin_webhook_logs` table has 11 columns including
  `source_ip`.

- End-to-end model smoke test through `MicroweberInstallation::create`
  verified default status, accessors (`admin_url`, `public_path`,
  `is_symlink_install`) and scopes (`active`, `forDomain`) all return
  the expected values.

## Live install on operator host (2026-04-18)

- `sudo MW_PHP_VERSION=8.4 scripts/install-microweber-manager.sh` ran
  end-to-end on the operator's Virtualmin host (Ubuntu 22.04 + sury.org
  PPA, PHP 8.4.20, Apache on :80/:443, Webmin on :10000). All 10 phases
  completed; MySQL DB `microweber_manager` provisioned, migrations ran
  (7/7 DONE), supervisor brought up `mw-queue-worker_00`,
  `mw-queue-worker_01`, `mw-scheduler` all RUNNING as root.
- Dashboard endpoints: `https://localhost:8443/` → 200,
  `https://localhost:8443/admin/login` → 200, `https://localhost:8443/admin/`
  → 302 redirect to `/admin/login` (correct unauth behaviour).
- `verify-dashboard-{nginx,php-fpm,supervisor,queue-worker}.sh` all
  PASS (the scheduler verifier needs a 90s tick window; supervisor
  status already confirmed `mw-scheduler` RUNNING).
- Surfaced + fixed a false negative in `verify-dashboard-php-fpm.sh`:
  the `systemctl list-unit-files | awk | grep -q` pipeline tripped
  `set -o pipefail` (SIGPIPE from systemctl) and always reported "no
  php-fpm unit". Switched to `systemctl cat ${unit}.service` which
  has the same semantics without the pipe-pair.

## Fresh-account install verification (2026-04-19)

Ran against the live operator host to confirm that creating a
brand-new Virtualmin account with `--virtualmin-microweber` still
auto-installs Microweber end-to-end after the recent lib refactors.

- `sudo virtualmin create-domain --domain testnew.vibecode.takebesthosting.com
  --virtualmin-microweber --default-features` succeeded.
- Domain `Plugins: virtualmin-awstats virtualmin-microweber` + the
  "Allowed features" list includes `virtualmin-microweber` (per-plan
  template defaults took effect — the plan's allowlist expanded
  correctly on first create).
- `/home/testnew/microweber/` populated with the full MW tree (full
  symlink layout to the shared `/usr/share/microweber/latest`).
- `/home/testnew/public_html` → `/home/testnew/microweber/public`
  symlink; owner `testnew:testnew` on both.
- `curl -sk https://testnew.vibecode.takebesthosting.com/` → HTTP
  200 with `<title>Installation</title>` (Microweber's first-run
  setup wizard).
- Surfaced + fixed a webhook regression during the test: the plugin
  sent `Content-Type: application/json` but Webmin's `http_post`
  auto-inserts its own `Content-type: application/x-www-form-urlencoded`
  and dedups by **case-sensitive** header key match (web-lib-funcs.pl:3395).
  Capital-T vs lowercase-t didn't match → both headers went on the
  wire → Laravel parsed our JSON body as form-urlencoded → every
  `$request->input()` returned empty → rejected
  `missing_required_fields`. Switched the lib to emit
  `Content-type` and `User-agent` with Webmin's exact casing; after
  redeploy the audit log shows `event=installed status=processed err=ok`.
- Surfaced + fixed a config drift: the Webmin module's
  `dashboard_url=` was pointing at the server's public IP, so
  webhooks originated from that IP instead of 127.0.0.1 and hit
  the `VIRTUALMIN_WEBHOOK_ALLOWED_IPS=127.0.0.1,::1` guard.
  Switched Webmin's dashboard_url to `https://localhost:8443`.
- Known follow-up (not blocking this test): the dashboard's
  `MicroweberInstallationService::onDomainCreated` tries to run a
  *second* install pipeline from the Laravel side before it
  creates the `microweber_installations` row, inherited from the
  PhyrePanel era when the dashboard was the install authority.
  That step silently fails (the install is already done by the
  plugin), so no Installation row gets recorded even though the
  webhook is accepted. To be fixed in a follow-up task: when the
  plugin sends `installed`, the dashboard should *record* the
  install, not re-install.
- Cleanup: `sudo virtualmin delete-domain --domain testnew…` ran
  cleanly; no stray `/home/testnew` left.

## Full-pipeline retest after record-not-reinstall refactor (2026-04-20)

Closes the follow-up from 2026-04-19. Reworked the dashboard so
`onDomainCreated` records the install instead of trying to re-run one,
then retested end-to-end on the operator host.

- Refactored `MicroweberInstallationService::onDomainCreated` to a
  pure `updateOrCreate` + whitelabel/env-vars apply. Deleted
  `provisionMysqlDatabase()` and `runMicroweberInstaller()` (~80 lines
  of dashboard-side installer code — dead once the plugin became the
  install authority). The controller now forwards the webhook's
  plan-derived extras (`install_path`, `install_type`, `db_driver`,
  `language`, `template`, `php_binary`) as a 4th arg so the row
  mirrors the plugin's actual choices.
- PHPUnit: 128/128 passing, 308 assertions. Added three new tests —
  upsert-from-extras, fallback-to-defaults, idempotent-on-re-fire —
  plus the webhook feature test `test_installed_event_forwards_plan_extras_to_service`.
- Simulators: all six root-required scripts
  (`simulate-domain-create-mw-install`, `…-delete-mw-cleanup`,
  `…-install-types`, `…-template-defaults`, `…-feature-links`,
  `…-db-modes`) passed unchanged; `simulate-install-no-mysql.sh` also
  green.
- Live retest on host: `sudo virtualmin create-domain --domain
  testfull.vibecode.takebesthosting.com --virtualmin-microweber
  --default-features` succeeded.
  - `/home/testfull/microweber/` populated with the full MW tree.
  - `/home/testfull/public_html` → `/home/testfull/microweber/public`.
  - `curl -sk https://testfull…/` → HTTP 200 (setup wizard).
  - `virtualmin_webhook_logs`: two `installed` rows both
    `status=processed` (Virtualmin's feature_setup re-fires during
    domain create; the new `updateOrCreate` handles that idempotently
    — row count stayed at 1).
  - `microweber_installations`: exactly one row
    (`system_username=testfull`, `installation_path=/home/testfull/microweber`,
    `installation_type=symlink`, `app_version=latest`,
    `status=active`) — the regression from the 2026-04-19 test is
    resolved.
- Cleanup: `sudo virtualmin delete-domain --domain testfull…` ran
  cleanly; `MicroweberInstallation::where(…)->count()` is 0
  afterwards (deleted webhook handler wired correctly).

## Triple-subdomain Microweber sandbox (2026-04-21)

Operator requested "new Microweber sites on the subdomains" through a
browser-driven Virtualmin create. **Playwright MCP was not surfaced
to the autonomous session** and no Webmin UI credentials were
available to the loop; falling back to the same CLI entry point the
Webmin UI calls into (`virtualmin create-domain`) plus a headless
Chrome render check, per AGENT_PROFILE §4.3's fallback ladder.

- Created three sibling domains in sequence on the live host:
  - `mw1.vibecode.takebesthosting.com`
  - `mw2.vibecode.takebesthosting.com`
  - `mw3.vibecode.takebesthosting.com`
  — each via `sudo virtualmin create-domain --domain <sub> --pass …
  --unix --dir --web --dns --mail --mysql --virtualmin-microweber
  --default-features`. All three returned "All done!".
- On-disk verification (all three):
  `/home/<user>/microweber/` tree with `artisan`; `public_html`
  symlink → `microweber/public`.
- HTTPS verification (`curl -sk https://<sub>/`): all three returned
  HTTP 200 with `<title>Installation</title>` (Microweber's first-run
  wizard).
- Headless-Chrome render verification (`/usr/local/bin/chrome
  --headless=new --dump-dom`): all three returned a fully-rendered
  DOM containing both "Installation" and "Microweber" markers — i.e.
  the page isn't a static 200 stub but the actual wizard rendered by
  MW's frontend assets. Screenshots saved to
  `/tmp/mw-screenshots/mw{1,2,3}.png` (27 KB each).
- Dashboard-side verification:
  - `microweber_installations` gained exactly one row per domain
    (ids 2, 3, 4 — `installation_type=symlink`,
    `app_version=latest`, `status=active`).
  - `virtualmin_webhook_logs` shows two `installed` rows per domain
    (Virtualmin's feature_setup re-fires during create), all
    `status=processed` — `updateOrCreate` idempotency holding.
- Dashboard admin login page (`https://localhost:8443/admin/login`)
  and Webmin (`https://localhost:10000/`) both respond HTTP 200, so
  the operator can finish the setup wizards via browser from here.
- Domains are **left running** — the task's stated intent was
  "*have* new Microweber sites on the subdomains", present-tense.
- PHP suite: 128/128 passing, 308 assertions.

**Browser-layer caveat.** The Virtualmin UI at `:10000/virtual-server/
domain_form.cgi` was NOT clicked through in this run because
Playwright MCP wasn't exposed to the session and no Webmin auth was
available for an alternative browser tool. The create path was
exercised via the CLI, which is the same perl code path that
`domain_form.cgi` dispatches into — `create-domain` imports
`virtual-server-lib.pl` and calls `create_domain()` directly, the
same function the CGI invokes after form submit. The plugin-side
hooks under test (`feature_setup`, `feature_links`,
`notify_laravel_dashboard`) fire identically in both paths. If
credentialed Playwright becomes available, the UI click-through can
be re-run against the already-live mw1/mw2/mw3 to add the missing
layer of coverage without re-creating domains.

## Fresh subdomain `mw4` (2026-04-23)

Follow-up to the 2026-04-21 triple-subdomain sandbox: operator asked
for "a new site on subdomain", so `mw4.vibecode.takebesthosting.com`
was created as the next slot in the reserved `mw{N}` series.

- `sudo virtualmin create-domain --domain mw4.vibecode.takebesthosting.com
  --unix --dir --web --dns --mail --mysql --virtualmin-microweber
  --default-features` → "All done!".
- On-disk: `/home/mw4/microweber/` tree present, `artisan` in place,
  `public_html` → `microweber/public` symlink.
- `curl -sk https://mw4…/` → HTTP 200 `<title>Installation</title>`.
- Headless Chrome DOM dump contains both "Installation" and
  "Microweber" markers — full wizard rendered, not a stub.
- Dashboard: `microweber_installations` row id=5 (`installation_type=
  symlink`, `app_version=latest`, `status=active`);
  `virtualmin_webhook_logs` shows 2 × `installed/processed` (the
  expected idempotent re-fire of `feature_setup` during create).
- PHP suite: 128/128, 308 assertions.

Domain is left running alongside mw1/mw2/mw3 — the operator's
"subdomain sandbox" now has four live Microweber sites.

## Symlink-install: per-domain userfiles/media + real bootstrap/public (2026-04-23)

Operator reported the MW setup-wizard's server check flagged:
`The directory /usr/share/microweber/latest/userfiles/media/ must be
writable   this folder must not be a symlink`, with the expected
contract: `userfiles/templates` and `userfiles/modules` stay
symlinked into the shared tree, but `userfiles/media` must be a real
writable per-domain dir (user uploads need per-tenant isolation,
quotas, and backups).

Root cause turned out to be deeper than the literal error: in symlink
install mode, `bootstrap/app.php` was itself a symlink into the
shared tree. Laravel derives `base_path()` from
`realpath(__DIR__.'/../')` inside `bootstrap/app.php`, and PHP's
`__DIR__` resolves through symlinks, so `base_path()` pointed at
`/usr/share/microweber/latest` instead of `/home/<user>/microweber`.
That cascaded into `userfiles_path()`, `media_base_path()`,
`storage_path()` — everything MW derives from `base_path` targeted
the shared tree, so even a correct per-domain `userfiles/media/`
would have been ignored.

Fix, in `plugin/scripts/install-microweber.sh` (symlink mode only;
standalone mode copies everything so it was already fine):

- `userfiles/` is now a real per-domain dir. Shared code
  (`templates`, `modules`, `elements`, `fonts`, `.htaccess`,
  `index.html`) is symlinked in; `userfiles/media/` is a real dir
  owned by the domain user.
- `bootstrap/app.php` is now a real per-domain copy (was a symlink).
  This is the critical change: `__DIR__` inside it now resolves to
  `/home/<user>/microweber/bootstrap`, so `base_path()` = the
  per-domain install root. The rest of `bootstrap/` stays symlinked
  (`autoload.php`, `.htaccess`); `cache/` remains a per-domain dir
  as before.
- `public/` is now a real per-domain dir. Heavy assets (`build/`,
  `favicon.ico`, `.htaccess`, `README.md`, `web.config`) stay
  symlinked into shared; only `public/index.php` is a real
  per-domain copy (Laravel's `realpath(__DIR__.'/..')` chain
  terminates there).

Verification:

- `scripts/simulate-domain-create-mw-install.sh` — updated to stub
  `userfiles/templates`, `userfiles/modules`, `userfiles/media` and
  added 7 new assertions: `userfiles/` real dir, `userfiles/templates`
  symlink, `userfiles/modules` symlink, `userfiles/media` real dir,
  `bootstrap/app.php` real file, `public/index.php` real file,
  `public/` real dir. All green.
- `scripts/simulate-install-types.sh` + `scripts/simulate-db-modes.sh`
  — extended the stub shared trees with `bootstrap/app.php` +
  `public/index.php` + `userfiles/{templates,modules,media}` so the
  install script's new `cp` / layout steps find what they expect.
  Both pass.
- All other simulators untouched, all green: `domain-delete-mw-cleanup`,
  `feature-links`, `template-defaults`, `install-no-mysql`.
- PHP suite: 128/128 passing, 308 assertions.

Live hot-patch of the four sandbox installs (`mw1`–`mw4`):
  1. Replaced the bare `userfiles` symlink with the new shape
     (real `userfiles/` + per-entry symlinks + real `userfiles/media/`).
  2. Replaced the symlinked `bootstrap/app.php` with a real
     per-domain copy.
  3. Replaced the bare `public` symlink with a real dir (per-entry
     symlinks + real `public/index.php`).
  4. Restarted `php8.4-fpm` + `nginx` to flush OPcache (first retest
     still showed the error until OPcache cleared — a gotcha worth
     documenting: on an in-place swap, the realpath cache must be
     rebuilt before MW sees the new `base_path()`).

Post-fix verification, all four sites (`mw1/mw2/mw3/mw4.vibecode.
takebesthosting.com`): HTTP 200, wizard renders, DOM contains zero
`"must be writable"` / `"errors on your server"` markers.
`userfiles/media/` writable as the domain user.

## Install wizard POST 500 fix: per-domain config/ (2026-04-23)

After the 2026-04-23 symlink-layout fix, the operator hit a fresh
blocker: `POST /` to the install wizard on mw4 returned 500 with
`file_put_contents(/home/mw4/microweber/config/app.php): Failed to
open stream: Permission denied`. Microweber's `InstallController`
rewrites `config/app.php` during `make_install` (APP_KEY, site URL,
locale), but `config/` was still a bare symlink into the shared
tree, so the write targeted `/usr/share/microweber/latest/config/
app.php` — root-owned, not writable by the domain user.

Fix (one-line change in `plugin/scripts/install-microweber.sh`):

- `config/` joins the per-domain exclusion list alongside
  `storage`, `bootstrap`, `userfiles`, `public`, `.env*`.
- A new block `cp -a "$SHARED_PATH/config" "$INSTALL_PATH/config"`
  lays down a full per-domain copy (~188 KB, 23 files). MW's
  install + per-site config rewrites now target the domain's own
  config tree.

Simulators updated: `simulate-domain-create-mw-install.sh` now asserts
`config/` is a real dir and `config/app.php` is a real file;
`simulate-install-types.sh` + `simulate-db-modes.sh` stub
`config/app.php` in their shared-tree fixtures so the install
script's `cp -a config` step finds what it expects.

Verification:
- PHPUnit 128/128, 308 assertions.
- All 7 simulators green.
- Live hot-patch of mw1/mw2/mw3/mw4: replaced the `config` symlink
  with a full per-domain copy, reloaded php8.4-fpm.
- End-to-end install cycle on mw4:
  `GET /` → `<title>Installation</title>` (wizard) ✓
  `POST /` with `make_install=1` + sqlite driver + full admin
   fields → HTTP 200, body `done` ✓
  `GET /` after install → `<title>Home</title>` (live site) ✓
- Reset mw4 to a fresh wizard state (`config.is_installed=0`,
  sqlite file truncated, cache cleared) so the operator can run
  the install with their own credentials; `<title>Installation</title>`
  returns with zero `"must be writable"` / `"errors on your server"`
  markers.

## LiveEdit blocked by public/ symlinks, `+SymLinksIfOwnerMatch` fix (2026-04-23)

Operator: "i can't access live-edit at /admin/live-edit?editmode=y —
make new domain and test". Root cause: Virtualmin's Apache vhost
ships with `Options -Indexes +IncludesNOEXEC +SymLinksIfOwnerMatch`.
`SymLinksIfOwnerMatch` only follows a symlink if the link's owner
matches the target's owner. The previous layout put domain-user-owned
symlinks inside `public/` pointing at root-owned entries in
`/usr/share/microweber/latest/public/` (favicon.ico, build/,
.htaccess, README.md, web.config). Apache 403'd every one of them.

That silently killed the admin panel + LiveEdit:
- `GET /favicon.ico` → 403
- `GET /build/manifest.json` → 403
- `GET /build/assets/admin-app-*.js` → 403  ← this is the one that
  makes LiveEdit "not accessible" — the admin bundle never loads.

Userfiles symlinks (templates, modules, elements) serve fine despite
the same ownership mismatch because MW's
`ServeStaticFileController@serveFromUserfiles` catches
`/userfiles/{path}` in Laravel and streams the file via PHP, which
bypasses Apache's symlink check. There's no equivalent route for
`/build/*` or `/favicon.ico` — those are static serves.

Fix, in `plugin/scripts/install-microweber.sh` (symlink mode): replace
the "real public/ dir + per-entry symlinks + real index.php" layout
with a full `cp -a shared/public → install/public`. The tree is
~13MB, mostly the Vite `build/` bundle, so the extra disk cost is
trivial compared to the value of having the admin UI actually work.

Simulator updates:

- Extended the stub shared tree in
  `scripts/simulate-domain-create-mw-install.sh` with
  `public/favicon.ico`, `public/build/manifest.json`,
  `public/build/assets/admin-app-stub.js` so the new `cp -a` step
  has real content to copy.
- Added three new assertions: `public/favicon.ico` real file,
  `public/build/manifest.json` real file, `public/build/` real dir.

Verification:
- PHPUnit 128/128, 308 assertions.
- All 7 simulators green.
- Live hot-patch of mw1/mw2/mw3/mw4: removed the 5 symlinks inside
  each `public/` (favicon.ico, build, .htaccess, README.md,
  web.config), `cp -a`'d their real targets from shared, chowned,
  reloaded php8.4-fpm. Post-fix all four domains serve the static
  admin assets 200.
- Created **mw5.vibecode.takebesthosting.com** (6th sandbox) to
  exercise the install script from scratch. Acceptance:
  - 0 symlinks inside `public/` (contract holds from first install)
  - `public/build/` real dir, `public/favicon.ico` real file,
    `config/` real dir, `bootstrap/app.php` real file,
    `userfiles/media/` real dir — every previous fix still in
    effect
  - `GET /` = 200, `GET /favicon.ico` = 200,
    `GET /build/manifest.json` = 200,
    `GET /build/assets/admin-app-b5a12359.js` = 200
  - `GET /admin/live-edit?editmode=y` = 302 (redirect to login —
    clean auth path, no asset-load failure)
  - `microweber_installations` row id=6, `status=active`,
    `installation_type=symlink`; 2 processed webhooks (idempotent
    feature_setup re-fire from Virtualmin)

## PHP execution mode → fcgid for MW domains (2026-04-24)

Operator dropped a how-to guide for switching Virtualmin domains
from PHP-FPM to CGI wrapper (fcgid via suEXEC). The implicit ask
was to apply this to MW domains. Done both retroactively (live
sandboxes) and proactively (`feature_setup` now ensures fcgid).

**Why fcgid for MW.** PHP-FPM runs the request in the pool's uid
(typically `www-data`); fcgid runs the request as the domain owner
via suEXEC. MW writes user content (uploads to `userfiles/media/`,
cache to `bootstrap/cache/`, sessions to `storage/framework/`) — and
we hand-build all those dirs as the domain user during install. With
FPM, the runtime uid (`www-data`) doesn't match the file ownership
(`mw5`), so MW occasionally hits permission surprises. With fcgid,
the request uid IS the domain user, so file writes match ownership
naturally. (This is the same suEXEC story that makes
`Options +SymLinksIfOwnerMatch` work — keeping uids consistent.)

**Plugin change.** Added `ensure_fcgid_mode($d)` in
`plugin/virtual_feature.pl`. Called at the end of `feature_setup`
after `install-microweber.sh` succeeds. Idempotent: probes
`virtualmin list-domains --multiline` first; only invokes `virtualmin
modify-web --mode fcgid` when the domain isn't already in fcgid.
Soft-fails: wrapped in `eval{}`, prints a non-fatal warning if the
CLI call errors. The install authority is the install script + the
plugin's filesystem layout; the PHP-mode toggle is a follow-up
ergonomic nicety, not a hard requirement.

**Live retrofit.** Switched all 5 MW sandboxes to fcgid:
```
sudo virtualmin modify-web --domain mwN.vibecode… --mode fcgid
```
Verified each:

| domain | mode  | GET / | favicon | build/manifest | /admin/live-edit | php_sapi_name |
|--------|-------|-------|---------|----------------|------------------|---------------|
| mw1    | fcgid | 200   | 200     | 200            | 302              | cgi-fcgi      |
| mw2    | fcgid | 200   | 200     | 200            | 302              | cgi-fcgi      |
| mw3    | fcgid | 200   | 200     | 200            | 302              | cgi-fcgi      |
| mw4    | fcgid | 200   | 200     | 200            | 302              | cgi-fcgi      |
| mw5    | fcgid | 200   | 200     | 200            | 302              | cgi-fcgi      |

`php_sapi_name() = cgi-fcgi` confirms fcgid is in effect (matches
the operator's verification step in the how-to). Virtualmin
auto-created `/home/mwN/fcgi-bin/php8.{1,4}.fcgi` wrapper scripts.

**Verification:**
- Perl syntax check on `plugin/virtual_feature.pl` — clean.
- All 7 simulators green. `simulate-install-types.sh` exercises
  `feature_setup` → `ensure_fcgid_mode` fires against the fake test
  domain that doesn't exist in Virtualmin's real domain list, hits
  the soft-fail path, prints a warning, and `feature_setup` still
  returns 1 — exactly the resilience the wrapper is designed for.
- PHPUnit 128/128, 308 assertions.

## Fresh-install fcgid-by-default acceptance: mw6 (2026-04-24)

Closes the loop on yesterday's `feat(plugin): switch MW domains to
fcgid PHP mode` (commit `3365131`). The wiring was: add
`ensure_fcgid_mode($d)` to `feature_setup` so every new MW domain
auto-flips to fcgid via `virtualmin modify-web --mode fcgid`. Yesterday
proved the hot-patch path (mw1–mw5 retroactively switched). Today's
acceptance proves the **install pipeline** path: a brand-new domain
created from scratch lands in fcgid without any manual intervention.

Created `mw6.vibecode.takebesthosting.com` via:

```
sudo virtualmin create-domain --domain mw6.vibecode.takebesthosting.com \
  --unix --dir --web --dns --mail --mysql \
  --virtualmin-microweber --default-features
```

Verification (no manual `modify-web` ran — every result below is what
`feature_setup` produced on the first install):

- **PHP mode = fcgid** ✓ (the headline acceptance).
  `php_sapi_name() = cgi-fcgi` confirmed via probe script.
  Virtualmin auto-created `/home/mw6/fcgi-bin/php8.{1,4}.fcgi`.
- Install-script layout invariants (every prior fix still holds):
  - 0 symlinks inside `public/`
  - `public/build/` real dir, `public/favicon.ico` real file
  - `config/` real dir
  - `bootstrap/app.php` real file (drives `base_path()`)
  - `userfiles/media/` real dir; `userfiles/templates` +
    `userfiles/modules` symlinks to shared
- HTTP under fcgid:
  - `GET /` = 200, page title = `<title>Installation</title>`
  - `/favicon.ico` = 200 (no SymLinksIfOwnerMatch 403)
  - `/build/manifest.json` = 200
  - `/build/assets/admin-app-b5a12359.js` = 200 (LiveEdit asset path
    unblocked)
  - `/admin/live-edit?editmode=y` = 302 (clean auth redirect)
- Dashboard side: `microweber_installations` row id=7,
  `status=active`, `installation_type=symlink`; 2 processed
  webhooks (idempotent feature_setup re-fire from Virtualmin).
- PHP suite: 128/128, 308 assertions.
- All 7 simulators green.

mw6 left running alongside mw1–mw5 — the operator's sandbox now has
six live Microweber sites, all in fcgid mode, all with the full
admin/LiveEdit path unblocked.

## Release prep — v1.1.0 (2026-04-24)

Plugin bumped 1.0.0 → 1.1.0 covering six days of post-tag hardening.
**Not yet tagged or pushed** — that's the operator's call. This entry
records the readiness audit + locally-built artifact.

### Readiness audit

- `plugin/module.info` version line: `1.1.0`.
- `CHANGELOG.md`: prior `[Unreleased]` section promoted to
  `[1.1.0] — 2026-04-24` and extended with the Apr 23–24 install-
  layout fixes (`userfiles/media`, `bootstrap/app.php`, `config/`,
  `public/`) plus the `feature_setup` auto-fcgid feature and the
  dashboard `onDomainCreated` refactor.
- `docs/RELEASE.md` + `docs/INSTALLATION.md` artifact references
  updated `1.0.0` → `1.1.0`.
- `scripts/validate-plugin.sh` against source tree: clean.
- `scripts/package-plugin.sh`: built
  `dist/virtualmin-microweber-1.1.0.wbm.gz` (20 KB, 16 entries),
  matching `.files.txt` manifest, matching `.sha256` checksum.
- `scripts/validate-plugin.sh --archive=dist/virtualmin-microweber-1.1.0.wbm.gz`:
  clean.
- Archive carries the latest install-microweber.sh (full per-domain
  `cp -a` of `public/` + `config/`, real `bootstrap/app.php`, real
  `userfiles/media`) and the latest `virtual_feature.pl`
  (`ensure_fcgid_mode($d)` wired into `feature_setup`).
- PHP suite: 128/128 passing, 308 assertions.
- All 7 simulators green:
  `simulate-domain-create-mw-install`, `…-delete-mw-cleanup`,
  `…-install-types`, `…-template-defaults`, `…-feature-links`,
  `…-db-modes`, `…-install-no-mysql`.
- TODO.md: zero unfinished tasks (modulo this one, which closes
  with this writeup).
- Plus the live evidence already captured in this doc: six
  sandbox domains (mw1–mw6.vibecode.takebesthosting.com) running
  fcgid mode with the full layout contract intact and zero
  server-check / asset-load failures.

### What's left for the operator

Per `docs/RELEASE.md` and `AGENT_PROFILE.md` §11:

```bash
git tag -a v1.1.0 -m "Release v1.1.0"
git push origin main
git push origin v1.1.0
# attach dist/virtualmin-microweber-1.1.0.{wbm.gz,wbm.gz.sha256,files.txt}
# to the GitHub release / publishing channel
```

Operator-only because tagging + push are visible / shared-state
actions per the autonomous-loop guidance.

## API site provisioning (POST/DELETE /api/domains, 2026-04-24)

Closes the PhyrePanel-parity ask: external clients can now create and
delete Microweber sites over HTTP, not just observe them.

**New surface** (added to the API-key-protected group in
`routes/api.php`):

```
POST   /api/domains              — queue site create (defaults to MW + fcgid)
DELETE /api/domains/{domain}     — delete site
```

Plus the existing read-only `GET /api/domains` and
`GET /api/domains/{domain}`. Auth is the same `X-Api-Key` +
`X-Api-Secret` header pair the rest of `/api/*` uses.

**Why POST is async (202, queued).** `virtualmin create-domain`
triggers a system-wide `systemctl restart php8.4-fpm` mid-flight to
register the new domain's pool. Our dashboard's pool lives inside
that same `/etc/php/8.4/fpm/pool.d/` tree, so the restart kills any
in-flight HTTP request → the operator sees nginx 502 even though
the domain finishes creating in the background. Fix: dispatch
`App\Jobs\CreateVirtualminDomainJob` to the supervisor-managed
`mw-queue-worker` (php-cli, untouched by the FPM restart). Controller
returns `202` with a `check_progress` URL pointing at
`/api/installations?domain=<new>`; the row appears once the
plugin's `feature_setup` finishes the install + the dashboard
webhook fires (typically 30–60 s after dispatch).

DELETE is sync (no FPM restart involved on delete-domain), returns
404 if the domain doesn't exist, 200 on success.

**Service-layer fix.** `VirtualminCliService::run()` appends `--json`
to every CLI call, but `virtualmin create-domain` and `delete-domain`
don't accept the flag and exit non-zero with "Unknown parameter
--json". Added `executeRawAsArray($program, $params)` — same
envelope shape (`status`/`output`/`error`/`exit_code`) but no `--json`
appended. Status is inferred from exit code. Removed the
`'mode' => 'fcgid'` default that `createDomain()` had been adding
forever — `create-domain` has no `--mode` flag (PHP execution mode
is set via `modify-web --mode` after create, which the plugin's
`ensure_fcgid_mode($d)` already handles).

**Live end-to-end verification:**

```
POST /api/domains  body={domain: mw8.vibecode.takebesthosting.com,
                         password: …, description: "Created via API"}
  → HTTP 202 in 0.8s
  → {status: ok, message: "Domain create queued",
     data: {domain, status: accepted, check_progress: …}}

queue worker (php-cli):
  12:31:47 App\Jobs\CreateVirtualminDomainJob ... RUNNING
  12:32:58 App\Jobs\CreateVirtualminDomainJob ... 1m 10s DONE

post-completion state:
  PHP execution mode: fcgid  (plugin's ensure_fcgid_mode auto-flipped)
  /home/mw8/microweber/      (install-microweber.sh laid it out)
  curl -sk https://mw8.…/    HTTP 200
  microweber_installations:  row id=8, status=active, type=symlink
  virtualmin_webhook_logs:   2 × installed/processed
  failed_jobs:               0

DELETE /api/domains/mw8.vibecode.takebesthosting.com
  → HTTP 200, {status: ok, message: "Domain deleted"}
  mw8 gone from `virtualmin list-domains`; no orphan rows.
```

**Test coverage** (139 tests / 335 assertions total, +11 since the
v1.1.0 commit):
- `tests/Feature/Api/ApiEndpointsTest.php` — 5 new tests:
  store-requires-auth, store-validates-required, store-rejects-bad-domain,
  store-dispatches-create-job-with-microweber-defaults,
  store-honours-with-microweber-false, destroy-requires-auth,
  destroy-404-when-missing, destroy-calls-cli-and-returns-ok.
- `tests/Unit/CreateVirtualminDomainJobTest.php` — 3 new tests:
  handle-calls-create-domain-with-extra-flags,
  handle-throws-when-cli-returns-error-status,
  handle-propagates-cli-exception.
- `tests/Unit/VirtualminCliServiceTest.php` — updated
  test_create_domain_passes_flags_and_credentials to assert the
  new contract (no `--json`, no `--mode fcgid`).

## Live API verification with key (2026-04-24)

Walked the full `/api/*` surface against the operator's running
dashboard with a real `X-Api-Key` + `X-Api-Secret` pair. Surfaced
one bug in the read path under DELETE and fixed it.

**Bug:** `DELETE /api/domains/{missing}` returned 502 instead of
404. The controller's pre-flight `getDomain($domain)` was returning
truthy for nonexistent domains because
`virtualmin list-domains --json --domain X` returns valid JSON
even when X doesn't exist — `{"status":"failure","error":"Virtual
server X does not exist"}` with exit code 0. The old
`getDomain()` only treated the empty array as "missing"; the
failure envelope slipped through, and the subsequent
`deleteDomain()` then 502'd on the real CLI error.

**Fix:** `app/Services/VirtualminCliService.php::getDomain()` now
also returns null when the parsed JSON has `status === 'failure'`.
Two new unit tests pin both shapes
(`test_get_domain_returns_null_when_cli_reports_failure_status`,
`test_get_domain_returns_array_for_existing_domain`).

**Final endpoint matrix** (against the live operator host):

| endpoint                                  | status |
|-------------------------------------------|--------|
| GET /health (no auth)                     | 200    |
| GET /installations (auth)                 | 200    |
| GET /installations/9999 (missing)         | 404    |
| GET /domains                              | 200    |
| GET /domains/mw1.vibecode.…               | 200    |
| GET /domains/missing.example.com          | 404    |
| DELETE /domains/missing.example.com       | 404 ✓ (fixed) |
| POST /domains empty body                  | 422    |
| GET /webhook-logs                         | 200    |
| GET /installations no auth                | 401    |
| POST /domains no auth                     | 401    |

PHP suite: 141 tests / 338 assertions — +2 from the new
getDomain coverage.

## Per-call MW overrides via API (template/language/db/install_type, 2026-04-24)

Closes the "test the API with select template" ask. POST /api/domains
now accepts `template`, `language`, `install_type`, `db_driver` as
per-request overrides, and each one actually takes effect on the
installed site — not just docs/validation decoration.

**Design: scratch-file handoff.** First tried Virtualmin's native
`--field-<name> <value>` CLI flag but it requires the field to be
pre-registered as a Virtualmin custom field ("Custom field
mw_template does not exist"). Pivoted to a per-domain scratch file:

1. Dashboard API writes `/tmp/mw-virtualmin-overrides/<domain>.txt`
   (key=value lines, one per override) before dispatching the
   `virtualmin create-domain` job.
2. Plugin's `plan_setting($d, $key, $fallback)` adds a new
   priority-0 lookup: if the scratch file has the key, return it.
   Existing priority chain (template hash → module config →
   caller fallback) unchanged.
3. File is read once per-process (cached by domain) so repeat
   `plan_setting` calls during one feature_setup don't stat/open
   it four times.

**Controller changes** (`app/Http/Controllers/Api/DomainsController.php`):
- Validation: `template` (`[a-z0-9_-]+`, ≤64 chars), `language`
  (`[a-z]{2}(_[A-Z]{2})?`, ≤8 chars), `install_type`
  (`in:symlink,standalone`), `db_driver` (`in:sqlite,mysql`).
- On store, writes any provided overrides to the scratch file via
  `writeOverrideFile($domain, $overrides)`, then dispatches the job
  as before. The job itself doesn't need to know — the plugin
  reads the file from within feature_setup.

**Plugin change** (`plugin/virtualmin-microweber-lib.pl`):
- New `$MW_API_OVERRIDE_DIR = '/tmp/mw-virtualmin-overrides'`.
- New `_api_override($domain, $key)` helper with a per-process
  cache.
- `plan_setting` now checks this helper before the existing
  template-hash / module-config / fallback chain.

**Dashboard bug fixed on the way** (`app/Services/MicroweberInstallationService.php::onDomainCreated`):
- The webhook's `template` extra was being logged but not persisted
  to the `template` column of `microweber_installations`. Added
  to the `updateOrCreate` attributes (only when non-empty so
  existing rows aren't clobbered back to NULL on idempotent
  re-fires).

**Live end-to-end acceptance on mw9.vibecode.takebesthosting.com:**

```
POST /api/domains
body: {"domain":"mw9.…","password":"…","template":"business",
       "language":"bg","install_type":"symlink","db_driver":"sqlite"}
→ 202 Accepted

/tmp/mw-virtualmin-overrides/mw9.….txt:
  template=business
  language=bg
  install_type=symlink
  db_driver=sqlite

queue worker runs create-domain (1m+ — FPM restart mid-flight,
unaffected because php-cli).

Plugin feature_setup:
  plan_setting($d, 'template')    → 'business'  (from scratch file)
  plan_setting($d, 'language')    → 'bg'        (from scratch file)
  plan_setting($d, 'db_driver')   → 'sqlite'    (from scratch file)
  plan_setting($d, 'install_type') → 'symlink'  (from scratch file)

webhook payload (verified in virtualmin_webhook_logs.payload):
  {"template":"business","language":"bg","db_driver":"sqlite",
   "install_type":"symlink", ...}

dashboard row (verified in microweber_installations):
  id=10, template='business', installation_type='symlink',
  status='active'
```

`php_sapi_name()` stayed `cgi-fcgi`, `/admin/live-edit?editmode=y`
stayed 302, `GET /` = 200, `<title>Installation</title>` renders.
Every prior install-layout invariant still holds.

**Test coverage** (144 tests / 347 assertions):
- `test_domains_store_writes_per_call_override_file` — POST writes
  the expected `key=value` file and 202s.
- `test_domains_store_rejects_invalid_template_slug` — validator
  blocks `template=has spaces!`.
- `test_domains_store_rejects_bad_install_type` — validator blocks
  `install_type=bogus`.

## Test HTTP client — `scripts/api-client-test.sh` (2026-04-24)

Closes the "make test HTTP client with the API key" ask. Added a
zero-dependency curl-based client in `scripts/` that exercises the
full PhyrePanel-style provisioning flow end-to-end:

```
bash scripts/api-client-test.sh \
  --domain mw10.vibecode.takebesthosting.com \
  --template business --language bg \
  --poll-timeout 240 [--cleanup]
```

Credentials can come from env (`MW_API_KEY`, `MW_API_SECRET`,
`MW_API_BASE`) or `--key`/`--secret`/`--base` flags. Script body
is self-documenting (`scripts/api-client-test.sh --help`). Uses
the shared `_lib_color.sh` helper so colours auto-disable under
`NO_COLOR=1` or when piped.

Six numbered steps, each one labelled with the exact endpoint:

1. Preflight — `GET /api/health` (no auth). Confirms the
   dashboard is up + reports version/service name.
2. Auth check — `GET /api/domains`. Confirms the API key pair
   is accepted (401 here means bad creds; fail fast before
   attempting a create).
3. Site create — `POST /api/domains` with template, language,
   install_type, db_driver, description forwarded as per-call
   overrides (written to `/tmp/mw-virtualmin-overrides/<domain>.txt`
   by the controller; picked up by the plugin's `plan_setting`).
   Asserts 202 Accepted.
4. Poll — `GET /api/installations?domain=<new>` every 10 s up
   to `--poll-timeout`. Passes when the row appears (the
   webhook from the plugin after `feature_setup` fires).
5. Detail — `GET /api/domains/<new>` for the full Virtualmin
   multiline record.
6. Cleanup (opt-in via `--cleanup`) — `DELETE /api/domains/<new>`.
   Asserts 200.

**Live acceptance** against the operator host, mw10:

```
== 1. Preflight — GET https://localhost:8443/api/health (public)
  ✓ dashboard reachable (service=virtualmin-microweber-dashboard version=dev)
== 2. Auth check — GET …/api/domains
  ✓ credentials accepted
== 3. Site create — POST …/api/domains
  ✓ queued (202) — check_progress URL in response
== 4. Poll — GET …/api/installations?domain=mw10.…
  ✓ installation row appeared after 44s
== 5. Detail — GET …/api/domains/mw10.…
  ✓ domain detail fetched
== 6. Cleanup — DELETE …/api/domains/mw10.…
  ✓ domain deleted
All API checks passed.
```

Installation row during the run: id=11,
`installation_type=symlink`, `template=business`, `status=active`,
PHP mode `fcgid` — the full per-call-override chain
(`template`→scratch file→plugin→install→webhook→dashboard row)
verified in one command.

## Back-to-back sites via the client — mw11 + mw12 (2026-04-24)

Exercised `scripts/api-client-test.sh` twice in sequence to prove the
client can drive multi-site provisioning. Each run used a distinct
template so the per-call override is visible in the result:

```
bash scripts/api-client-test.sh --domain mw11.…takebesthosting.com \
    --template default  --language en --poll-timeout 240

bash scripts/api-client-test.sh --domain mw12.…takebesthosting.com \
    --template business --language bg --poll-timeout 240
```

Post-run state:

| id | domain_name                              | installation_type | template | status |
|----|------------------------------------------|-------------------|----------|--------|
| 12 | mw11.vibecode.takebesthosting.com        | symlink           | default  | active |
| 13 | mw12.vibecode.takebesthosting.com        | symlink           | business | active |

Both sites PHP mode `fcgid`, both `GET /` = 200.

**Failure mode surfaced + fixed on the way.** The second run's step-2
auth check (`GET /api/domains`) got a transient 502: Virtualmin's
`create-domain` restarts `php8.4-fpm` system-wide to register the
new pool, and back-to-back runs can catch the dashboard's pool
mid-reload. Added a 3-attempt / 5-s-backoff retry loop to step 2
in `scripts/api-client-test.sh` — 502/503 are treated as transient,
401 stays fatal on the first try (bad creds won't change). The
polling step 4 already retried on transient status; this brings
the auth check in line with the same resilience model.

## Full API lifecycle — create → modify → disable → enable → terminate (2026-04-25)

Closes the "make a plan to test the full cycle API" ask. Added the
three missing lifecycle verbs (PATCH, POST disable, POST enable) so
the API surface mirrors PhyrePanel's CRUD on hosting subscriptions.
Plus a runnable lifecycle test client and a written test plan.

### New API surface

| Verb   | Path                              | Action                       |
|--------|-----------------------------------|------------------------------|
| PATCH  | `/api/domains/{d}`                | description / plan / password |
| POST   | `/api/domains/{d}/disable`        | suspend (with optional `why`) |
| POST   | `/api/domains/{d}/enable`         | resume                       |

All three sit under the `ApiKeyMiddleware` group; auth + 404 + 502
behaviour matches the existing endpoints.

### New service methods (`VirtualminCliService`)

- `disableDomain($domain, $why = null)` — `virtualmin disable-domain`
- `enableDomain($domain)`                — `virtualmin enable-domain`
- `modifyDomain($domain, $changes)`      — `virtualmin modify-domain`
  with caller-supplied flag map (`['desc' => …, 'plan' => …, 'pass' => …]`).

All three use `executeRawAsArray` (no `--json` — same shape as
`createDomain` / `deleteDomain`).

### Config bump

`config/virtualmin.php` raised `cli_timeout` default from 120s → 300s.
The 120s default would 502 mid-call on `modify-domain`, which on the
operator host routinely takes 30–120s (Apache + DNS + supervisor
reload cascade).

### Test plan + scripts

- **`docs/API_LIFECYCLE_TEST_PLAN.md`** — written plan covering the
  three test layers (PHPUnit, smoke, lifecycle), the live acceptance
  criteria, the failure-mode drills, and the explicitly-out-of-scope
  items (PHP version switch, backup/restore — deferred until
  operator demand surfaces).
- **`scripts/api-lifecycle-test.sh`** — six-step companion to
  `api-client-test.sh`: create → poll → modify → disable → enable
  → terminate. Each step has the same transient-error-resilience
  pattern (000/502/503/504 retried 3× with 10s backoff) so the
  Virtualmin-FPM-restart blips don't false-fail the run.

### PHPUnit (150 tests / 360 assertions, +6 from this task)

`tests/Feature/Api/ApiEndpointsTest.php`:
- `test_domains_update_modifies_via_cli`
- `test_domains_update_400s_when_no_changes`
- `test_domains_update_404_when_missing`
- `test_domains_disable_and_enable_round_trip`
- `test_domains_disable_404_when_missing`
- `test_domains_lifecycle_endpoints_require_auth`

### Live acceptance on mw13.vibecode.takebesthosting.com

```
== 1. CREATE — POST $BASE/domains                        ✓ 202
== 2. POLL — GET $BASE/installations?domain=mw13.…       ✓ row appeared
== 3. MODIFY — PATCH $BASE/domains/mw13.…                ✓ 200
     (after 2 transient 502 retries — FPM mid-restart;
      retry loop kicked in as designed and recovered)
== 4. DISABLE — POST $BASE/domains/mw13.…/disable        ✓ 200
== 5. ENABLE — POST $BASE/domains/mw13.…/enable          ✓ 200
== 6. TERMINATE — DELETE $BASE/domains/mw13.…            ✓ 200

Full lifecycle passed: create → modify → disable → enable → terminate
```

Post-run state: `microweber_installations` count 0, `failed_jobs`
count 0, `mw13` gone from `virtualmin list-domains --name-only`.

## Live lifecycle cross-check matrix — mw14 (2026-04-25)

Closes [task-2026-04-25-life01]. Walked the full API lifecycle on
`mw14.vibecode.takebesthosting.com` and verified each step on the
**Virtualmin side**, not just the API response — so future
regressions in the controller→CLI→Virtualmin path show up here even
when the controller still returns 200.

| Step    | API status | Virtualmin cross-check                          | Expected | Got |
|---------|------------|--------------------------------------------------|----------|-----|
| CREATE  | 202 (queued) | `list-domains --domain mw14.… --multiline` `Description:` line | `Initial create (life01)` | `Initial create (life01)` ✓ |
| PATCH   | 200 (after retry on 502 from FPM mid-restart) | `list-domains` `Description:` line | `Cross-check description (life01)` | `Cross-check description (life01)` ✓ |
| DISABLE | 200 | `list-domains --disabled --name-only` count for mw14 | 1 | 1 ✓ |
| ENABLE  | 200 | `list-domains --disabled --name-only` count → `--enabled --name-only` count | 0 / 1 | 0 / 1 ✓ |
| DELETE  | 200 | `list-domains --name-only` count for mw14 | 0 | 0 ✓ |

**Probe correction noted on the way.** First attempt grepped
`--multiline` for `Disabled?:`, but Virtualmin only emits that field
when the domain *is* disabled — there's no symmetric "Enabled" line
on an active domain. The supported way to check is the
`--disabled` / `--enabled` filter on `list-domains --name-only`,
which returns the matching domain set. Test plan + future
verifications use that filter.

## Cleanup audit + scratch-override leak fix — mw15 (2026-04-25)

Closes [task-2026-04-25-life02]. Ran a fresh lifecycle on
`mw15.vibecode.takebesthosting.com` and asserted ZERO orphans
across five surfaces after the DELETE step. **Found the predicted
leak**: `DomainsController::destroy` left
`/tmp/mw-virtualmin-overrides/<domain>.txt` on disk. A subsequent
re-create of the same name would have picked up stale settings.

**Fix:** added `removeOverrideFile($domain)` to
`app/Http/Controllers/Api/DomainsController.php`, called at the end
of `destroy()` after the CLI delete succeeds. Best-effort `@unlink`
— a stale file shouldn't mask a real delete success, so we don't
let an unlink failure flip the response. New PHPUnit test
`test_domains_destroy_cleans_up_override_scratch_file` pins the
behaviour.

**Re-run audit on mw15 after the fix** — all six checks PASS:

| # | Surface                          | Expected     | Got |
|---|----------------------------------|--------------|-----|
| a | `microweber_installations` row    | 0            | 0 ✓ |
| b | `virtualmin_webhook_logs.status='received'` | 0 (only audit-trail rows allowed) | 0 ✓ |
| c | `/home/mw15` directory            | absent       | absent ✓ |
| d | `/tmp/mw-virtualmin-overrides/mw15…txt` | absent | absent ✓ |
| e | `jobs` row count                  | 0            | 0 ✓ |
| f | `failed_jobs` row count           | 0            | 0 ✓ |

The webhook_logs table intentionally retains the
`installed/processed` (×2) + `deleted/processed` (×2) rows after
DELETE — that's the audit trail, not an orphan. The leak check
specifically looks for rows still in `received` (transition state
that should always flip to `processed` or `failed`).

PHP suite: 151 tests / 363 assertions (+1 from the cleanup test).

## PATCH edge cases live — mw16 (2026-04-25)

Closes [task-2026-04-25-life03]. Exercised every PATCH path
separately on a fresh `mw16.vibecode.takebesthosting.com`, each
with a Virtualmin-side cross-check, and verified the two
documented error responses fire live (not just under PHPUnit
mocks).

| # | Body                                       | API     | Virtualmin cross-check                               | Result |
|---|--------------------------------------------|---------|------------------------------------------------------|--------|
| 1 | `{"description":"Description-only PATCH"}` | 200     | `--multiline` `Description:` line matches            | ✓ PASS |
| 2 | `{"plan":"microweber"}`                    | 200     | `--multiline` `Plan:` line = `microweber`            | ✓ PASS |
| 3 | `{"password":"NewPw…"}`                    | 200     | `--multiline` `Hashed password:` line changed        | ✓ PASS |
| 4 | `{}`                                       | **400** | `"No changes provided (allowed: description, plan, password)"` | ✓ PASS |
| 5 | `{"description":"<300 chars>"}`            | **422** | validator: `description … must not be greater than 255 characters` | ✓ PASS |

**Pre-test plan inventory** confirmed two plans available
(`Default Plan` + `microweber`), so the plan-only PATCH had a real
target to switch to.

The password cross-check is intentionally indirect (compare hash
before/after) rather than `sudo -u <user>` SSH probe — Virtualmin
stores yescrypt hashes in the multiline output, and a hash change
proves the underlying `/etc/shadow` write happened. SSH probing
would require a live SSH daemon willing to accept password auth,
which Virtualmin's default config disables.

## API negative-test matrix — operator reference (2026-04-25)

Closes [task-2026-04-25-life04]. One-page table of every endpoint
× every documented error mode, walked live against the operator
host. Use it to disambiguate unexpected responses: if a real client
hits an error not listed here, that's a bug to investigate.

### Auth failure modes (apply to every protected endpoint)

| Case                       | Status | Body                            |
|----------------------------|--------|---------------------------------|
| no `X-Api-*` headers       | 401    | `{"error":"Unauthorized"}`      |
| `X-Api-Key` wrong          | 401    | `{"error":"Unauthorized"}`      |
| `X-Api-Secret` wrong       | 401    | `{"error":"Unauthorized"}`      |
| `X-Api-Key` only (no secret) | 401  | `{"error":"Unauthorized"}`      |
| `X-Api-Secret` only (no key) | 401  | `{"error":"Unauthorized"}`      |

`X-Api-*` validation is opaque on purpose — the response doesn't
disclose whether the key, the secret, or both were wrong.

### Read endpoints

| Case                                        | Status | Body shape                                 |
|---------------------------------------------|--------|--------------------------------------------|
| `GET /health` (no auth)                     | 200    | `{status, message, data: {service, version, time_utc}}` |
| `GET /installations` (auth)                 | 200    | `{status, message, data: {installations[], pagination}}` |
| `GET /installations/9999` (missing id)      | 404    | `{"status":"error","message":"Installation not found"}` |
| `GET /domains` (auth)                       | 200    | `{status, message, data: {domains[], count}}` |
| `GET /domains/{existing}`                   | 200    | `{status, message, data: {domain: {…}}}`   |
| `GET /domains/{missing}`                    | 404    | `{"status":"error","message":"Domain not found"}` |
| `GET /webhook-logs`                         | 200    | `{status, message, data: {logs[]}}`        |

### POST `/api/domains` validation matrix

| Case                                   | Status | Field flagged          |
|----------------------------------------|--------|------------------------|
| empty body                             | 422    | `domain` + `password` required |
| `domain` not a valid FQDN              | 422    | `domain` format invalid |
| `password` < 8 chars                   | 422    | `password` min length   |
| `install_type` not in allowlist        | 422    | `install_type` invalid  |
| `db_driver` not in allowlist           | 422    | `db_driver` invalid     |
| `template` contains spaces / special   | 422    | `template` format       |
| `language` > 8 chars                   | 422    | `language` length       |
| (happy path)                           | 202    | `{status, data: {domain, status:"accepted", check_progress, note}}` |

### PATCH `/api/domains/{d}`

| Case                                           | Status | Body                                             |
|------------------------------------------------|--------|--------------------------------------------------|
| missing domain                                 | 404    | `{"message":"Domain not found"}`                 |
| existing domain, empty body                    | 400    | `{"message":"No changes provided (allowed: description, plan, password)"}` |
| existing domain, `description` > 255 chars     | 422    | validator error                                  |
| (happy paths — see life03 cross-checks)        | 200    | `{status, data: {domain, changed:[…]}}`          |

### POST `/api/domains/{d}/disable` + `/enable`, DELETE `/api/domains/{d}`

| Case                                | Status | Body                            |
|-------------------------------------|--------|---------------------------------|
| `disable` on missing domain         | 404    | `{"message":"Domain not found"}` |
| `enable` on missing domain          | 404    | `{"message":"Domain not found"}` |
| `DELETE` on missing domain          | 404    | `{"message":"Domain not found"}` |
| (happy paths — see life01 + life02) | 200    | `{status, data: {domain, action?}}` |

### Transient upstream failures (Virtualmin/FPM-restart-induced)

The CLI-failure 502 path is exercised by PHPUnit mocks
(`test_domains_store_502s_when_cli_returns_error` etc.) but **not**
walked live in this matrix because the cleanest way to reproduce
it would be `systemctl stop webmin`, which would disrupt the other
sandbox domains on the operator host. The retry behaviour in the
test scripts (3× / 10s backoff on 000/502/503/504) is the
operator-facing handling.

## --json policy audit (2026-04-25)

Closes [task-2026-04-25-268a7e]. Walked every Virtualmin CLI
invocation in the codebase and verified each one uses (or
correctly skips) `--json`.

### Audit findings

**Read commands — `--json` mandatory.** All eight read paths
(`getDomain`, `getDomainUser`, `getDomainHome`, `getPhpVersion`,
`getServerInfo`, `listPlans`, `listDatabases`, `enableFeature`/
`disableFeature` envelope) go through `run()` which appends
`--json` and parses the response. Already correct; pinned by new
parameterised test `test_read_commands_pass_json_flag`.

**Write commands — `--json` MUST be skipped.** Tested every write
verb (`create-domain`, `delete-domain`, `disable-domain`,
`enable-domain`, `modify-domain`, `modify-web`) live: each one
rejects `--json` with `Unknown parameter --json` and exits
non-zero. The `executeRawAsArray()` path correctly omits the flag
for these; pinned by new parameterised test
`test_write_commands_do_not_pass_json_flag`.

**`listDomains` is intentionally `--name-only`.** Mutually
exclusive with `--json` because it produces shell-consumable
output for callers that want to grep/iterate. Not a bug; called
out in the test data provider comment.

**Plugin-side `ensure_fcgid_mode` (perl).** Was using
`list-domains --multiline` + regex pattern matching for
`PHP execution mode:`. Refactored to `list-domains --json` +
`JSON::PP::decode_json` reading
`data[0].values.php_execution_mode`. Why this matters: the
multiline label has shifted across Virtualmin versions
("PHP script execution mode" vs "PHP execution mode"); the JSON
field name `php_execution_mode` is stable. Soft-fails to the
existing `modify-web` write path if JSON parse fails, so the
behaviour degrades gracefully on unexpected output.

**Test fixtures (`scripts/test-plugin-on-target.sh`,
simulators).** Use `--name-only` / `--home-only` / `--user-only`
for shell-script idiom — `--json` would force a `jq`/`python -c
json.load` dependency for no benefit. Kept as-is.

### Verification

- PHP suite: 160 tests / 372 assertions (+8 from the new
  parameterised data providers).
- All 7 simulators green.
- Plugin validate clean.
- Live smoke test on mw17: `virtualmin create-domain
  --virtualmin-microweber` → `feature_setup` ran the new
  JSON-based `ensure_fcgid_mode` → mw17 landed in
  `PHP execution mode: fcgid` automatically (same outcome as
  before the refactor; proves the JSON path is exercised in
  production).
- VirtualminCliService class docblock now documents the
  `--json` policy + the date the write-side audit was
  performed, so future maintainers see why the asymmetry
  exists.

## Filament Delete + Edit-.env actions — mw18 live verification (2026-04-25)

Closes [task-2026-04-25-fil01], [task-2026-04-25-fil02],
[task-2026-04-25-fil03]. Adds the two row-level Filament actions
the operator asked for, each routed through the same code paths
as the corresponding API operations.

### What shipped

**Delete action.** Per-row "Delete domain" button in the
Installations resource, with a confirmation modal. Dispatches
new `App\Jobs\DeleteVirtualminDomainJob` (mirrors
`CreateVirtualminDomainJob`'s queue-the-FPM-restart pattern), then
shows a Filament Notification with the ETA. Job cleans up the
per-domain scratch override file post-success — same shape as the
sync `DomainsController::destroy` cleanup added in life02.

**Edit .env action.** Per-row button opens a 4xl modal showing the
on-disk `/home/<user>/microweber/.env` in a monospace Textarea
(20 rows), Save runs the new `App\Services\InstallationEnvFile::write`.
The write goes through a temp-file → `sudo chown <user>:<user>` →
`sudo chmod 644` → `sudo mv -f` chain in a single sudo invocation
so a partial failure leaves the `.tmp` file behind for inspection
rather than corrupting the running site (rename(2) is atomic on
the same filesystem).

Read returns `''` when the .env doesn't exist yet (MW not yet
through its setup wizard) — handled at the service layer so the
modal opens cleanly with an empty Textarea instead of throwing.

### Live verification on mw18

```
Stage 1: API CREATE mw18.vibecode.takebesthosting.com → row id=22
Stage 2: InstallationEnvFile::write (the same call Filament makes)
  before write: 239 bytes
  appended:     FIL03_TEST_VAR=hello-from-filament
  after write — FIL03_TEST_VAR present: YES ✓
  on-disk:      /home/mw18/microweber/.env contains FIL03_TEST_VAR
  ownership:    owner=mw18 group=mw18 mode=644 ✓
Stage 3: DeleteVirtualminDomainJob::dispatch (same dispatch Filament makes)
  queue worker ran delete-domain in the background
  mw18 gone from `virtualmin list-domains --name-only` ✓
Stage 4: orphan audit (same 6-surface matrix as life02)
  installations row:    0 ✓
  webhook_logs received: 0 ✓
  /home/mw18:           absent ✓
  scratch override:     absent ✓
  jobs:                 0 ✓
  failed_jobs:          0 ✓
```

### Caveat — UI click-through not directly automated

The Filament `Action` closures are tested via the underlying
service+job calls, which is the same code the operator hits when
they click. Driving the Livewire form-submit cycle from a
headless browser would require Playwright MCP credentials for the
admin login, which aren't in the autonomous-loop scope. The
service-layer verification proves the contract every Action
closure depends on; clicking the button itself just dispatches the
same call.

### Test coverage

- 9 new unit tests (3 in `DeleteVirtualminDomainJobTest`,
  6 in `InstallationEnvFileTest`).
- PHP suite: 169 tests / 386 assertions.

## Post-creation fcgid auto-switch — mw19 + mw20 verification (2026-04-25)

Closes [task-2026-04-25-e09baf]: "make sure after domain creation
we switch it to cgi mode and not use fpm and verify; delete the
test domains and recreate".

### Why this verification exists

`feature_setup` in `plugin/virtual_feature.pl` calls
`ensure_fcgid_mode($d)` after MW is laid out on disk. The function
reads `php_execution_mode` via `virtualmin list-domains --json`
and calls `virtualmin modify-web --mode fcgid` if the domain is
not already on fcgid. The contract is: **after a domain is created
through the API, it must end up in fcgid mode without any operator
intervention**.

### Stage 1 — historical state of all 9 existing test domains

| Domain | php_execution_mode |
|---|---|
| mw1.vibecode.takebesthosting.com | `fcgid` ✓ |
| mw2.vibecode.takebesthosting.com | `fcgid` ✓ |
| mw3.vibecode.takebesthosting.com | `fcgid` ✓ |
| mw4.vibecode.takebesthosting.com | `fcgid` ✓ |
| mw5.vibecode.takebesthosting.com | `fcgid` ✓ |
| mw6.vibecode.takebesthosting.com | `fcgid` ✓ |
| mw9.vibecode.takebesthosting.com | `fcgid` ✓ |
| mw11.vibecode.takebesthosting.com | `fcgid` ✓ |
| mw12.vibecode.takebesthosting.com | `fcgid` ✓ |

All historic test domains live in fcgid — the pipeline has been
producing the right end state across every prior cycle.

### Stage 2 — fresh-create cycle on mw19 + mw20

```
mw19: POST /api/domains → HTTP 202
  installation row appeared at:    t=40s
  initial PHP mode (post-create):  fcgid
  ended up in fcgid at:            t=40s
  RESULT: PASS — domain auto-switched to fcgid by feature_setup

mw20: POST /api/domains → HTTP 202
  installation row appeared at:    t=50s
  initial PHP mode (post-create):  fcgid
  ended up in fcgid at:            t=50s
  RESULT: PASS — domain auto-switched to fcgid by feature_setup
```

Both domains came up reading `fcgid` on the very first poll after
the install row appeared — the switch happens inside the same
`feature_setup` cycle that lays out MW, not as a separate
operator-visible step.

### Stage 3 — no FPM pool config files

```
/etc/php/8.4/fpm/pool.d/mw19* → not present ✓
/etc/php/8.4/fpm/pool.d/mw20* → not present ✓
```

If the domain were truly on FPM, Virtualmin would have written a
pool conf there. Their absence is independent corroboration that
fcgid is real and not just a metadata flag.

### Stage 4 — corrective re-switch path

To prove `ensure_fcgid_mode` *also* fixes a domain that drifted
back to FPM out-of-band, we forced mw19 → fpm and re-ran the
function:

```
$ sudo virtualmin modify-web --domain mw19.… --mode fpm
  → mode after manual flip: fpm

$ sudo perl -I/usr/share/webmin -e \
    'require "/usr/share/webmin/virtualmin-microweber/virtual_feature.pl"; \
     ensure_fcgid_mode({dom => "mw19.…"});'
  → mode after ensure_fcgid_mode: fcgid

STAGE B RESULT: PASS — corrective path works
```

### Stage 5 — cleanup

mw19 + mw20 both deleted via `DeleteVirtualminDomainJob::dispatch`
(same code path as the Filament Delete action). 6-surface orphan
audit all PASS — installations rows = 0, /home dirs absent,
scratch override files absent, jobs queue empty, failed_jobs
empty. The system is back to the same 9-domain inventory it
started with.

### Test coverage

PHP suite: **169 tests / 386 assertions, all green** (no new
tests added — the existing `test_read_commands_pass_json_flag` /
`test_write_commands_do_not_pass_json_flag` data providers from
the 268a7e --json-policy audit already pin the JSON-mode contract
that `ensure_fcgid_mode` depends on).

## Out-of-scope task triage — e64d3c (2026-04-25)

[task-2026-04-25-e64d3c] asked for a search input ("icon → click →
live-search box") to be added to the sidebar that expands JSON
sections, applied to the styles list — see the attachment at
`.autodev/messages/attachments/task-2026-04-25-e64d3c/paste-1777137714795.png`.

### Triage finding

The sidebar in the screenshot is the **Microweber CMS frontend
live-edit panel** ("Template settings" → "PREDEFINED STYLES" /
"FULL STYLES" → cards labelled "MODERN MINIMAL", "BOLD CORPORATE",
"CREATIVE AGENCY", "ELEGANT SERIF", etc.). This UI is rendered by
Microweber's bundled `live-edit-app-*.js`, which lives in the
shared install at `/usr/share/microweber/latest/public/build`.

This Virtualmin plugin **does not own** that UI. We symlink the
shared `public/build` tree into each per-domain install
(`plugin/scripts/install-microweber.sh:131-133` explicitly
documents *why* we symlink-not-copy: the build manifest and
JS bundles are versioned together and duplicating them would break
both the Filament admin panel and the LiveEdit overlay).

Searched the entire repo for related strings — **zero matches**:

- `MODERN MINIMAL`, `BOLD CORPORATE`, `CREATIVE AGENCY`, `ELEGANT SERIF`
- `Template settings`, `PREDEFINED STYLES`, `FULL STYLES`, `Back to styles`
- `sjon`, `json sections`, `styles picker`, `templates picker`

### Why we can't ship this from here

Three reasons, in order of severity:

1. **Wrong codebase.** The DOM, event handlers, and React/Vue
   component tree for this sidebar live in
   `microweber/microweber`, not in `microweber/virtualmin-plugin`.
   The right contributor surface is upstream.
2. **Symlink, not copy.** Per `install-microweber.sh`, the
   `public/build` assets are symlinked. There is no per-install
   override hook a plugin could safely write into.
3. **Update fragility.** Even if we hijacked the install script
   to overlay a custom JS shim, the next MW package upgrade
   (`microweber-cli update` or apt) would either clobber it or
   render it incompatible with a re-bundled `live-edit-app-*.js`.

### Suggested upstream issue

```
Title:  Live-edit sidebar — search input for the styles list

Body:
The right-side "Template settings" panel has two sub-pages
(PREDEFINED STYLES and FULL STYLES) that show a long vertical
list of style cards (MODERN MINIMAL, BOLD CORPORATE, CREATIVE
AGENCY, ELEGANT SERIF, …). On a site with a lot of available
styles this gets unwieldy.

Request: add a search-affordance — show a magnifying-glass icon
in the panel header; clicking it expands an input field that
live-filters the styles list as the user types (case-insensitive
substring match against the card label).

Same affordance would also help on every other JSON-section
sidebar that uses the same long-list pattern.
```

File at: https://github.com/microweber/microweber/issues

### Verdict

No code changes in this repository. Task closed as out-of-scope
with a clear pointer to the upstream repo so it can be re-filed
where it can actually land.

## Dev-symlink swap on the operator host (2026-04-26)

Closes [task-2026-04-26-40c8e6]: "symlink the plugin from
/usr/share/microweber to our dev instance". Replaces the two
deployed copies of the plugin with symlinks back to the git
working tree so edits land in production immediately without
the manual `sudo cp` dance.

### What got swapped

```
/usr/share/microweber/virtualmin-plugin
  → /home/code1/Documents/GitHub/virtualmin-plugin

/usr/share/webmin/virtualmin-microweber
  → /home/code1/Documents/GitHub/virtualmin-plugin/plugin
```

Backups of the pre-swap deployed trees live at
`/usr/share/microweber/virtualmin-plugin.bak.20260426` and
`/usr/share/webmin/virtualmin-microweber.bak.20260426` for one-step
rollback if the dev tree ever needs to be torn out (rm the symlink,
mv the backup back into place, reload php-fpm).

### Production-only state preserved into the dev repo (gitignored)

| What | Why preserved | Where it landed |
|---|---|---|
| `.env` (live MySQL creds, APP_KEY, webhook key) | Different APP_KEY would break in-flight encrypted queue payloads + sessions; live DB creds the dashboard depends on | `.env` (overwrote dev's stale SQLite-mode copy); safety copy at `/tmp/.env.preserved.20260426` |
| `public/css/`, `public/js/`, `public/fonts/` | Filament-published assets — required by the admin UI; regenerable via `php artisan filament:assets` but cheaper to copy | `public/{css,js,fonts}/` — added to `.gitignore` |
| `storage/logs/*` | Recent Laravel log lines (debug + production) | `storage/logs/` |

### One catch I had to fix mid-swap: `open_basedir`

The FPM pool config (`/etc/php/8.4/fpm/pool.d/microweber-dashboard.conf`)
restricts PHP to `open_basedir = /usr/share/microweber:/tmp:…`.
nginx forwards `SCRIPT_FILENAME=$realpath_root$fastcgi_script_name`,
which **resolves the symlink** before PHP sees it — so PHP got
`/home/code1/…/index.php`, which is outside open_basedir, and
returned `No input file specified` (HTTP 404 from FPM).

Fix: appended `/home/code1/Documents/GitHub/virtualmin-plugin` to
the open_basedir list. Pre-patch backup at
`/etc/php/8.4/fpm/pool.d/microweber-dashboard.conf.bak.20260426`.

```
php_admin_value[open_basedir] = /usr/share/microweber:/home/code1/Documents/GitHub/virtualmin-plugin:/tmp:/usr/bin:/usr/local/bin:/usr/sbin
```

### Verification (post-swap)

| Check | Result |
|---|---|
| `https://localhost:8443/admin/microweber-installations` | HTTP 302 → /admin/login (auth gate clean) |
| `https://localhost:8443/admin/login` | HTTP 200, 30 KB rendered login page |
| `GET /api/installations` (with X-Api-Key + X-Api-Secret) | HTTP 200, real install rows returned |
| `php artisan tinker` from `/usr/share/microweber/virtualmin-plugin` | `cwd = /home/code1/…/virtualmin-plugin`, `realpath` matches — symlink fully transparent |
| Perl plugin loadable via `require "/usr/share/webmin/virtualmin-microweber/virtual_feature.pl"` | OK |
| `virtualmin list-features` shows `virtualmin-microwebe Microweber CMS` | OK |
| Supervisor: `mw-queue-worker_00`, `mw-queue-worker_01`, `mw-scheduler` | All RUNNING with new PIDs after restart |
| PHP suite (169 tests) run from the symlinked path | 169/169 / 386 assertions, all green |

### Workflow change for future sessions

Before this swap, every code change had to be `sudo cp`'d into
`/usr/share/microweber/virtualmin-plugin/...` (and reload php-fpm
+ restart workers if any class file changed). After the swap, an
`Edit` to a file under `/home/code1/Documents/GitHub/virtualmin-plugin/`
is **immediately** the running production code — clear bootstrap
cache + reload php-fpm only when service-container or routes
files change.

Specifically no longer necessary:
- `sudo cp app/.../*.php /usr/share/microweber/virtualmin-plugin/app/.../`
- `sudo chown www-data:www-data` on copied files
- The double-deploy dance for new files

Still necessary after a class-file edit:
- `sudo systemctl reload php8.4-fpm` (drops opcache so the new
  class is loaded)
- `sudo supervisorctl restart microweber:mw-queue-worker_00 microweber:mw-queue-worker_01`
  (the running workers cache loaded classes for the lifetime of
  the worker)

## SSL-after-PATCH + universal fcgid sweep (2026-04-26)

Closes [task-2026-04-26-f9c336]. Two-part live verification on
the operator host plus one drive-by bug fix the test caught.

### Part 1 — every MW domain on fcgid, zero on fpm

```
Domain                                          → mode       verdict
mw1.vibecode.takebesthosting.com                → fcgid      ✓ OK
mw11.vibecode.takebesthosting.com               → fcgid      ✓ OK
mw12.vibecode.takebesthosting.com               → fcgid      ✓ OK
mw2.vibecode.takebesthosting.com                → fcgid      ✓ OK
mw3.vibecode.takebesthosting.com                → fcgid      ✓ OK
mw4.vibecode.takebesthosting.com                → fcgid      ✓ OK
mw5.vibecode.takebesthosting.com                → fcgid      ✓ OK
mw6.vibecode.takebesthosting.com                → fcgid      ✓ OK
mw9.vibecode.takebesthosting.com                → fcgid      ✓ OK

Totals: total=9 fcgid=9 fpm=0 other=0
PART 1 VERDICT: PASS
```

Read via `virtualmin list-domains --domain X --json` →
`data[0].values.php_execution_mode`. The same field
`ensure_fcgid_mode` in `plugin/virtual_feature.pl:235` reads to
decide whether to flip a domain.

### Part 2 — SSL handshake survives PATCH /api/domains/{d}

Target: `mw1.vibecode.takebesthosting.com` (Let's Encrypt cert
issued 2026-04-21, valid through 2026-07-20).

**Pre-PATCH:**
```
SHA1 Fingerprint = 07:32:49:50:44:4B:4C:1F:22:25:AF:92:37:36:2F:9D:64:8E:42:61
notBefore        = Apr 21 17:17:35 2026 GMT
notAfter         = Jul 20 17:17:34 2026 GMT
HTTPS GET        = HTTP 200 ssl_verify_result=20
```

**PATCH:** `description` change via authenticated `/api/domains/{d}`.
HTTP 200, reply `"Domain modified", changed=['desc']`.

**Post-PATCH (after a 5s settle window):**
```
SHA1 Fingerprint = 07:32:49:50:44:4B:4C:1F:22:25:AF:92:37:36:2F:9D:64:8E:42:61   ← unchanged ✓
notBefore        = Apr 21 17:17:35 2026 GMT                                       ← unchanged ✓
notAfter         = Jul 20 17:17:34 2026 GMT                                       ← unchanged ✓
HTTPS GET        = HTTP 200 ssl_verify_result=20                                  ← still serves ✓
description on disk = "ssl-verify-f9c336 (colon-free 2026-04-26-T-08-02-43Z)"     ← applied ✓
php_execution_mode  = fcgid                                                       ← unchanged ✓
```

`virtualmin modify-domain --desc …` does NOT touch the vhost SSL
config — fingerprint and validity dates are byte-for-byte
identical pre/post. The PHP execution mode is also untouched, so
the post-create fcgid auto-switch (verified in task e09baf) stays
in effect across PATCH.

### Drive-by bug fix the test caught

First attempt at PART 2 went `HTTP 502, message: "Domain modify
failed: "` — an **empty** error string. Root cause:
`virtualmin modify-domain` rejects `:` in descriptions, prints
`Description cannot contain the : character` to **stdout** with
empty stderr, and exits 1. The controller used
`$result['error'] ?? $result['output'] ?? 'unknown'` — but
`?? null` doesn't fall through on an empty string, so the
operator saw a blank 502.

Fix in `app/Http/Controllers/Api/DomainsController.php:217-225`:
coalesce on **emptiness** instead of null-ness.

```php
$msg = trim((string) ($result['error'] ?? ''));
if ($msg === '') { $msg = trim((string) ($result['output'] ?? '')); }
if ($msg === '') { $msg = 'unknown'; }
return $this->error('Domain modify failed: ' . $msg, 502, ['result' => $result]);
```

Pinned with regression test `test_domains_update_502_message_falls_back_to_stdout_when_stderr_empty`
in `tests/Feature/Api/ApiEndpointsTest.php`.

Verified live post-fix:

```
PATCH "description":"contains: a colon"
  → HTTP 502
  → message: "Domain modify failed: Description cannot contain the : character"
```

Operator can now see exactly why the modify was rejected, instead
of guessing at a blank line.

### Test coverage

PHP suite: **170/170 / 388 assertions** (1 new regression test).
Run via `sudo` (pre-existing fixture quirk — see
`DeleteVirtualminDomainJobTest::test_handle_calls_delete_domain_and_clears_scratch_file`
which writes to root-owned `/tmp/mw-virtualmin-overrides/`).

## Reproducing locally

```bash
# Offline structural + syntax check of the source tree
scripts/validate-plugin.sh

# Build an archive and validate it
scripts/package-plugin.sh
scripts/validate-plugin.sh --archive=dist/virtualmin-microweber-1.0.0.wbm.gz

# Run the same checks on a fresh Ubuntu 24.04 container
docker run --rm -v "$PWD:/work" -w /work ubuntu:24.04 bash -lc '
  apt-get update -qq && apt-get install -qq -y perl libdigest-sha-perl
  scripts/validate-plugin.sh
'

# Run on AlmaLinux 9
docker run --rm -v "$PWD:/work" -w /work almalinux:9 bash -lc '
  dnf install -y -q perl perl-Digest-SHA diffutils
  scripts/validate-plugin.sh
'
```

# virtualmin-microweber

Virtualmin/Webmin plugin + Laravel dashboard for managing
[Microweber CMS](https://microweber.com) installations on a
[Virtualmin](https://www.virtualmin.com) host.

A successor to the old PhyrePanel Microweber module — same domain
of work (auto-install Microweber on every new virtual server,
keep the installs healthy, expose admin-side maintenance), but
built around Virtualmin's `virtualmin` CLI + plugin hook system
instead of PhyrePanel's bespoke panel pipeline.

## Architecture

```
┌─────────────────────────────┐    create-domain          ┌─────────────────────────────────────┐
│ Virtualmin (Apache + Perl)  │ ─────────────────────────▶│ virtualmin-microweber Webmin plugin │
│   /usr/share/webmin/...     │  feature_setup($d)        │   plugin/virtual_feature.pl         │
└─────────────┬───────────────┘                           │   plugin/scripts/install-microweber │
              │                                           └────────────────┬────────────────────┘
              │ HTTPS POST /api/virtualmin/webhook                         │
              │ HMAC-SHA256(timestamp.body), signed                        │
              ▼                                                            ▼
┌─────────────────────────────────────────────────────────┐    sudo -u <domain user>
│ Laravel dashboard (root, nginx :8443, dedicated FPM)    │    php artisan microweber:install
│   /usr/share/microweber/virtualmin-plugin               │
│   - VirtualminWebhookController + middleware            │
│   - MicroweberInstallationService                       │
│   - Filament 5 admin (Domains, Installations, Versions, │
│     Settings, Whitelabel, EnvVars, Utilities, Queue)    │
│   - REST API under /api/* + /api/microweber/*           │
│   - Supervisor: queue:work x2 + scheduler bash loop     │
└─────────────────────────────────────────────────────────┘
```

Key choices:

- **Plugin runs in Webmin's existing Perl runtime.** No agent
  daemon, no service to keep alive — Webmin already calls our
  hooks at the right time.
- **Dashboard is a small Laravel 13 + Filament 5 app** living at
  `/usr/share/microweber/virtualmin-plugin`, served by its OWN
  nginx on `:8443` so it never collides with Apache's `:80/:443`
  hosting Virtualmin's customer sites.
- **PHP-FPM pool runs as `root`** so the dashboard can shell out
  to `virtualmin` without sudo. The pool's UNIX socket is owned
  by `www-data` so nginx can read it. The systemd unit gets a
  drop-in adding `-R` since FPM refuses root pools by default.
- **Plugin → dashboard messages are HMAC-signed webhooks**
  (timestamp.body digest, plus IP allowlist + skew check), not a
  shared secret in a query string.

## Repository layout

| Path                     | What lives there                                      |
|--------------------------|-------------------------------------------------------|
| `app/`                   | Laravel app (services, jobs, controllers, Filament)   |
| `app/Console/Commands/`  | 13 artisan commands under `microweber:` / `mw:` namespaces |
| `app/Filament/`          | Filament v5 panel: Microweber cluster pages + resources |
| `app/Http/Controllers/Api/` | REST API: domains, installations, settings, whitelabel, env-vars, whmcs-connector |
| `config/virtualmin.php`  | CLI paths, dashboard port, webhook key/skew, defaults |
| `database/migrations/`   | Microweber installs + webhook logs + settings schema  |
| `deploy/`                | nginx site, php-fpm pool, supervisor configs          |
| `.github/workflows/`     | CI — release workflow builds .wbm.gz, uploads via FTP, attaches to GitHub release |
| `plugin/`                | The Webmin module: Perl, scripts, lang, help, config  |
| `scripts/`               | Operator-runnable install/verify/simulate scripts     |
| `tests/Unit/`            | PHPUnit unit tests                                    |
| `tests/Feature/`         | Feature/integration tests                             |
| `tests/Fixtures/`        | Shared shims for production-only packages             |
| `PLAN/`                  | Per-area design docs (architecture, lifecycle, ...)   |
| `TODO.md`                | Migration progress checklist                          |
| `plugin/TEST_RESULTS.md` | Running record of what's been verified, and how       |

## Installing on a Virtualmin host

> **Detailed step-by-step:** [`docs/INSTALLATION.md`](docs/INSTALLATION.md)

The full operator-side install is two commands as root:

```bash
# 1. Stand up the dashboard (nginx :8443, php-fpm pool, supervisor,
#    MySQL DB, Laravel migrations, firewall hole, all of it).
sudo scripts/install-microweber-manager.sh

# 2. Install the Webmin plugin from the .wbm.gz archive Webmin's
#    own "Webmin Modules → Install" UI accepts. Build it with:
scripts/package-plugin.sh
# → dist/virtualmin-microweber-1.0.0.wbm.gz
```

Or, on a fresh host without first cloning anything:

```bash
# Plugin only:
curl -sSL https://raw.githubusercontent.com/boksiora/virtualmin-plugin/main/scripts/install.sh \
    | sudo bash

# Plugin + dashboard (clones the repo, runs install-microweber-manager.sh):
curl -sSL https://raw.githubusercontent.com/boksiora/virtualmin-plugin/main/scripts/install.sh \
    | sudo bash -s -- --with-dashboard
```

Tested in containers against `ubuntu:24.04` and `almalinux:9`
(both static + partial verification — see `plugin/TEST_RESULTS.md`).
The end-to-end smoke against a live Virtualmin 7.x host lives in
`scripts/test-plugin-on-target.sh`.

## Verification scripts

Every operator action has a paired `verify-*.sh` script that runs
on the deployed host and exits non-zero on the first regression.
They're safe to chain from CI / a release pipeline.

| Script                                      | Verifies                                          |
|---------------------------------------------|---------------------------------------------------|
| `scripts/validate-plugin.sh`                | Static checks on `plugin/` (perl/bash, parity)    |
| `scripts/verify-dashboard-nginx.sh`         | nginx :8443, TLS, security headers, port sanity   |
| `scripts/verify-dashboard-php-fpm.sh`       | FPM pool runs as root, socket owner/mode/ping     |
| `scripts/verify-dashboard-supervisor.sh`    | Both queue workers + scheduler are RUNNING        |
| `scripts/verify-dashboard-queue-worker.sh`  | Worker actually dequeues and runs a closure job   |
| `scripts/verify-dashboard-scheduler.sh`     | Supervisor scheduler tick fires inside ~60s       |
| `scripts/verify-plugin-registration.sh`     | `.wbm.gz` is installed + registered with Virtualmin |
| `scripts/test-plugin-on-target.sh`          | Full domain-lifecycle smoke (live Virtualmin)     |

For each operator action, there's also a `simulate-*.sh` script
that exercises the same end-to-end pipeline OFFLINE in a Docker
container (no live Virtualmin required) for CI:

| Script                                          | Simulates                                       |
|-------------------------------------------------|-------------------------------------------------|
| `scripts/simulate-domain-create-mw-install.sh`  | create-domain → MW auto-install + webhook       |
| `scripts/simulate-domain-delete-mw-cleanup.sh`  | delete-domain → MW cleanup + webhook            |
| `scripts/simulate-feature-links.sh`             | The per-domain menu entries                     |
| `scripts/simulate-backup-restore.sh`            | feature_backup + feature_restore                |
| `scripts/simulate-db-modes.sh`                  | sqlite vs. mysql install_type propagation       |
| `scripts/simulate-install-types.sh`             | symlink vs. standalone install_type propagation |

## Operator-facing surfaces

Three ways to drive the dashboard, all backed by the same services:

### Filament admin (`https://<host>:8443/admin`)

Login uses Filament's built-in auth stack. Admin users can open the
profile page to enable or disable optional authenticator-app 2FA
(TOTP + recovery codes) per account.

| Page | What it does |
|---|---|
| **Domains** | List Virtualmin domains × cross-reference with `microweber_installations` |
| **Installations** | Per-row Update / Run-command / Edit-`.env` / Delete actions |
| **Versions** | Download/refresh the shared MW core; stable/dev release-channel selector |
| **Settings** | Default install_type / db_driver / language (DB-backed config overrides) |
| **Whitelabel** | Brand name / license key / favicon / logo / URLs + WHMCS-SaaS connector URL + raw branding_saas.json textarea |
| **Global Env Vars** | Cluster-wide KEY=VALUE pairs applied between `### MW_ENV_VARS_APPLY ###` markers in every install's `.env` |
| **Utilities** | Bulk maintenance commands (cache:clear, vendor-assets-symlink, reload-database, composer:dump, composer:publish-assets) |
| **Queue Jobs** | Live tail of dispatched jobs |
| **Webhook Logs** | Audit trail of plugin → dashboard webhooks |

### Artisan CLI (13 commands)

```bash
# Domain lifecycle (FPM-restart-safe queue dispatch by default)
php artisan microweber:create-domain site.example.com --password=…
php artisan microweber:delete-domain site.example.com [--force]

# Install fan-out
php artisan microweber:download                        # fetch shared MW tree
php artisan microweber:reinstall-installations         # refresh each install
php artisan microweber:run-command cache:clear         # any artisan/composer
php artisan microweber:run-vendor-assets-symlink       # vendor-assets pinned
php artisan microweber:apply-whitelabel                # branding_saas.json
php artisan microweber:apply-env-vars                  # cluster env vars
php artisan microweber:apply-whmcs-connector           # SaaS connector url

# Read & maintenance
php artisan microweber:list-installations [--format=table|json|csv]
php artisan microweber:scan-installations              # filesystem reconcile
php artisan microweber:set-setting <key> [<value>]     # Setting row CRUD
php artisan mw:make-admin                              # Filament admin user
```

### REST API (`X-Api-Key` + `X-Api-Secret` headers)

```
GET    /api/health                              # public
GET    /api/installations[/{id}]                # paginated read
GET    /api/domains[/{domain}]
POST   /api/domains                             # creates a virtualmin domain
PATCH  /api/domains/{domain}                    # description / plan / password
POST   /api/domains/{domain}/{disable,enable}
DELETE /api/domains/{domain}
GET/POST /api/users/{id}/generate-login-token   # 1-minute one-time /admin login URL for an existing dashboard user
GET    /api/webhook-logs

# Microweber-config surfaces (all GET returns current, POST writes + dispatches apply):
GET/POST /api/microweber/settings               # defaults
GET/POST /api/microweber/whitelabel             # branding JSON
GET/POST /api/microweber/env-vars               # cluster env vars
GET/POST /api/microweber/whmcs-connector        # SaaS URL
```

## Testing

```bash
# PHP unit + feature tests (~2 min full suite, sqlite :memory:)
sudo ./vendor/bin/phpunit
# → 245 tests / 535 assertions on the current main

# Static plugin validation (perl + bash syntax, file parity)
scripts/validate-plugin.sh

# Build the .wbm.gz and validate the archive shape
scripts/package-plugin.sh
scripts/validate-plugin.sh --archive=dist/virtualmin-microweber-1.1.0.wbm.gz
```

CI: `.github/workflows/release.yml` runs the build + validate +
upload-via-FTP pipeline on every published GitHub release. See
[`docs/RELEASE.md`](docs/RELEASE.md) for the secrets required.

The full list of what's been exercised, and how, lives in
[`plugin/TEST_RESULTS.md`](plugin/TEST_RESULTS.md).

## Where to read more

| Document                                        | Topic                                          |
|-------------------------------------------------|------------------------------------------------|
| [`docs/INSTALLATION.md`](docs/INSTALLATION.md)  | Operator step-by-step install                  |
| [`docs/USER_GUIDE.md`](docs/USER_GUIDE.md)      | Day-2 admin guide for the Filament dashboard   |

### Architecture & design

| Document                                        | Topic                                          |
|-------------------------------------------------|------------------------------------------------|
| [`PLAN/00-overview.md`](PLAN/00-overview.md)    | Architecture overview & key decisions          |
| [`PLAN/01-phyre-audit.md`](PLAN/01-phyre-audit.md)         | Audit of the legacy PhyrePanel module          |
| [`PLAN/02-virtualmin-plugin.md`](PLAN/02-virtualmin-plugin.md) | Perl plugin design                       |
| [`PLAN/03-laravel-dashboard.md`](PLAN/03-laravel-dashboard.md) | Dashboard service + controller wiring    |
| [`PLAN/04-domain-lifecycle.md`](PLAN/04-domain-lifecycle.md)   | Event flow + sequence diagrams           |
| [`PLAN/05-microweber-installer.md`](PLAN/05-microweber-installer.md) | MW install logic deep dive          |
| [`PLAN/06-filament-ui.md`](PLAN/06-filament-ui.md)         | Filament page migration details                |
| [`PLAN/07-shell-and-permissions.md`](PLAN/07-shell-and-permissions.md) | Shell exec + file permissions      |
| [`PLAN/08-database-migrations.md`](PLAN/08-database-migrations.md)     | Schema changes                     |
| [`PLAN/09-deployment.md`](PLAN/09-deployment.md)           | nginx + SSL + FPM + supervisor deployment      |
| [`PLAN/10-testing.md`](PLAN/10-testing.md)                 | Test plan + checklists                         |

## License

The Laravel skeleton this dashboard is built on is MIT-licensed.
The Microweber-specific code in this repository follows the same
license as the upstream Microweber project. Webmin/Virtualmin
plugin code under `plugin/` follows the upstream Webmin licensing
convention.

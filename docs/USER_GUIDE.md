# virtualmin-microweber — Admin User Guide

Day-2 guide for the operator running Microweber installs on a
Virtualmin host through this plugin's Filament dashboard. Pairs
with [`docs/INSTALLATION.md`](INSTALLATION.md) (which gets you to
a working install) and [`README.md`](../README.md) (which orients
you to the codebase).

> **Audience.** A hosting admin or support engineer who needs to
> see what's installed, run maintenance commands across every
> domain, push whitelabel/env-vars changes, and troubleshoot a
> sick install. SSH access is helpful but most of what's below is
> reachable from the dashboard's web UI.

---

## Where the dashboard lives

| Surface         | URL / path                                                        |
|-----------------|-------------------------------------------------------------------|
| Web UI          | `https://<host>:8443/admin`                                       |
| App on disk     | `/usr/share/microweber/virtualmin-plugin`                         |
| Logs            | `/usr/share/microweber/virtualmin-plugin/storage/logs/`           |
| Webhook log     | `<webmin module config>/webhook.log` (plugin side)                |
| Queue table     | `jobs` in the dashboard's MySQL DB (`microweber_manager` default) |
| Install records | `microweber_installations` in the same DB                         |

A first login needs a Filament user. Use `mw:make-admin` — it's the
orchestrator-friendly companion to Filament's stock `make:filament-user`
(accepts flags, idempotent, generates a random password when one isn't
supplied):

```bash
cd /usr/share/microweber/virtualmin-plugin

# Interactive — prompts for name + email + password
sudo -u root php artisan mw:make-admin

# Non-interactive — Ansible / Terraform / GH Actions
sudo -u root php artisan mw:make-admin --email=ops@example.com --password='s3cr3t!'

# Auto-generate the password (printed once at the end of the run)
sudo -u root php artisan mw:make-admin --email=ops@example.com
```

Re-running with the same email resets the password rather than failing,
which is handy for "I forgot my password" recovery. From then on,
`https://<host>:8443/admin/login` accepts those credentials.

---

## The navigation tree

Everything under the **"Microweber Management"** group:

```
Microweber Management
├── Server Status            ← dashboard widget (counts + version)
├── Virtualmin Domains       ← which domains exist + their MW status
├── Installations            ← canonical CRUD over MicroweberInstallation rows
├── Versions                 ← shared MW tree management
├── Whitelabel               ← branding settings (writes setting('microweber.whitelabel'))
├── Env Vars                 ← per-fleet .env entries
├── Settings                 ← module-level settings (no SSL setting under Virtualmin)
└── Utilities                ← bulk maintenance commands (cache clear, composer dump, …)
```

Layout details and PhyrePanel-vs-Virtualmin diffs are in
[`PLAN/06-filament-ui.md`](../PLAN/06-filament-ui.md).

---

## Server Status (overview widget)

The first card on the dashboard. Pulls four stats:

| Stat                  | Source                                                                |
|-----------------------|------------------------------------------------------------------------|
| Virtualmin domains    | `virtualmin list-domains --name-only` (cached 60s)                     |
| Microweber installs   | `MicroweberInstallation::active()->count()`                            |
| Needs attention       | `disabled` + `errored` row counts                                      |
| Shared MW version     | First file found in `version.txt` / `VERSION` / `src/version.txt`      |

If "Needs attention" is non-zero, the **Domains** page below
shows you which ones.

---

## Virtualmin Domains page

The fastest way to triage "what's installed where". Lists every
domain Virtualmin reports, joined left against
`microweber_installations` so you see four states per row:

| Badge          | Meaning                                                       |
|----------------|---------------------------------------------------------------|
| **Installed**  | DB row exists, status = `active`                              |
| **Disabled**   | DB row exists, status = `disabled` (domain currently suspended)|
| **Error**      | DB row exists, status = `error` — the install needs attention |
| **None**       | Virtualmin knows the domain, dashboard has no record of MW    |

### When you see "None" but you expect "Installed"

Two common causes:

1. The Microweber feature wasn't enabled when the domain was
   created — re-create or run `virtualmin enable-feature` for it.
2. The plugin's webhook to the dashboard failed at the time. Re-
   sync state with the scanner (next section).

### When you see "Error"

Open the install row from the **Installations** page, look at
`updated_at` and any error notes, then:

- Try `microweber:reinstall-installations --installation=<id>`
  to rebuild that one install from the shared tree.
- If `installation_path` is missing on disk, run the scanner
  with `--prune` to mark it gone and clean up DB drift.

---

## Installations (CRUD over the install records)

Standard Filament resource. Columns map to the
`microweber_installations` table — `domain_name`, `system_username`,
`installation_path`, `installation_type` (symlink / standalone),
`status` (active / disabled / error), `created_at`.

You'll mostly use this page to **see** state, not to mutate it
(domain create/delete is driven from Virtualmin, not here). The
useful manual edits are:

- **Mark an install `disabled`** when you've suspended a customer
  account out-of-band; it pauses the bulk utilities for that row.
- **Mark an install `active`** to bring it back into the bulk
  job rotation.

Direct-delete from this UI is allowed but does NOT trigger the
plugin's `feature_delete` script — it just removes the DB row.
Use Virtualmin to actually delete the customer's domain.

---

## Versions / shared Microweber tree

The dashboard manages ONE shared MW source tree (default
`/usr/share/microweber/latest`). Per-domain installs symlink into
it, so an upgrade of the shared tree propagates automatically to
every symlink install.

### Trigger a download

From the dashboard:
**Microweber Management → Versions → Download Microweber**.

From the CLI:

```bash
cd /usr/share/microweber/virtualmin-plugin
sudo -u root php artisan microweber:download
# → "microweber:download dispatched to queue"
```

The job:
1. `chmod +x` on the shared-server-scripts shell scripts
2. Pulls the core, modules, and templates into the shared tree
3. Calls `microweber:reinstall-installations` so existing
   per-domain installs pick up the new version

It's safe to run during the day — the supervisor queue worker
processes it asynchronously and per-install reinstall failures
are logged (Log::error) without aborting the rest of the run.

### Watch progress

```bash
sudo tail -f /usr/share/microweber/virtualmin-plugin/storage/logs/queue-worker.log
```

A cold cache run can take several minutes. The
`Versions` page shows a progress badge while the job is queued
or running.

---

## Whitelabel

Apply branding across every install. The page has three sections:

1. **Brand identity** — structured fields for the common case:
   `brand_name`, `license_key`, `favicon_url`, `logo_url`,
   `support_url`, `marketplace_url`. Each maps to a key in
   `branding_saas.json` (form-side keys are operator-friendly,
   JSON-side keys match what upstream MW reads — see
   `Whitelabel::STRUCTURED_FIELDS`).

2. **SaaS / WHMCS connector** — a single TextInput for the
   WHMCS or Microweber-SaaS billing URL. Persisted as
   `Setting('microweber.whmcs_url')`. On Save (when non-empty),
   the apply job writes `<install>/userfiles/modules/whmcs-connector/settings.json`
   into every install via vendor `MicroweberWhmcsConnector`.
   Independent of branding_saas.json — different file, different
   apply path.

3. **Raw branding_saas.json** (collapsed by default) — a
   monospace textarea for the full JSON. Useful for advanced
   keys not surfaced as structured fields. **Save semantics**:
   the textarea is parsed first (preserves any custom keys);
   structured fields with non-empty values are then merged ON
   TOP, so structured wins on conflict.

Save dispatches `ApplyWhitelabelToWebsites` (always) AND
`ApplyWhmcsConnectorToWebsites` (when WHMCS URL non-empty), each
walking `microweber_installations` and per-install-failures
log-and-swallow so one bad install can't block the rest.
The license_key flows into `DownloadMicroweber` so subsequent
shared-tree downloads pick up premium templates and module
connectors.

CLI / API equivalents:

```bash
php artisan microweber:apply-whitelabel
php artisan microweber:apply-whmcs-connector
# or:
curl -X POST https://host:8443/api/microweber/whitelabel \
    -H "X-Api-Key: …" -H "X-Api-Secret: …" \
    -d '{"branding":{"brand_name":"Acme","license_key":"…"}}'
curl -X POST https://host:8443/api/microweber/whmcs-connector \
    -H "X-Api-Key: …" -H "X-Api-Secret: …" \
    -d '{"whmcs_url":"https://billing.example.com"}'
```

---

## Env Vars

Push fleet-wide `.env` entries to every Microweber install. The
page is at `Microweber → Global Env Vars` (distinct from the
per-row "Edit .env" action on the Installations resource — that
edits one install's full file; this page edits cluster-wide
vars between `### MW_ENV_VARS_APPLY ### / ### END_MW_ENV_VARS_APPLY ###`
markers in every install's `.env`, leaving operator edits
outside the markers untouched).

Storage: `Setting('microweber.env_vars')` — preserves the
operator's exact textarea (whitespace, comments, order) so
re-opening the page shows the same content. Each line is parsed
as `KEY=VALUE`:

- Whitespace is trimmed on both sides of KEY and VALUE.
- Blank lines and lines starting with `#` (comments) are skipped.
- Lines without `=` are ignored.
- Values with `=` survive intact (parser uses
  `explode('=', $line, 2)`), so URL fragments like
  `APP_URL=https://host/?x=1&y=2` are safe.
- CRLF / CR / LF line endings all parse identically.

Empty input short-circuits — saving an empty Env Vars page does
nothing to existing installs.

CLI / API equivalents:

```bash
php artisan microweber:apply-env-vars
# or:
curl -X POST https://host:8443/api/microweber/env-vars \
    -H "X-Api-Key: …" -H "X-Api-Secret: …" \
    -d '{"env_vars":{"FOO":"bar","BAZ":"qux"}}'
```

The full set of contract assertions is in
`tests/Unit/EnvVarsApplyTest.php` and
`tests/Unit/ApplyEnvVarsToWebsitesTest.php`.

---

## Utilities (bulk maintenance commands)

The page that runs an artisan or composer command across every
install (or one target). Routes through `App\Jobs\RunInstallationCommands`,
which:

- Iterates `MicroweberInstallation` (filtered by id if you set
  `--installation-id=` from the CLI)
- For each row, runs the command as the domain's unix user via
  `sudo -u <user> -H <bin> <args>`
- Re-applies `chown <user>:<user>` and `chmod 775` on
  `<install>/storage` + `<install>/public/storage` after every
  invocation
- Logs per-install errors and KEEPS GOING — one bad install
  doesn't abort the batch

### What you can run

| Command                          | Routed to       | Use it for                              |
|----------------------------------|-----------------|------------------------------------------|
| `cache:clear`                    | artisan         | After config or template tweaks          |
| `microweber:vendor-assets-symlink` | artisan       | After installing a new module/template   |
| `microweber:reload-database`     | artisan         | After a Microweber schema upgrade        |
| `composer:dump`                  | `composer dump-autoload` | After dropping a class into a vendor folder |
| `composer:publish-assets`        | `composer publish-assets` | After `composer:dump` for asset publishers |
| anything else                    | artisan default | Any artisan command Microweber ships     |

### Skip conditions (per install)

The bulk job will silently skip — and log a warning — when any
of these are true for an install:

- `system_username` is missing on the row
- `installation_path` directory doesn't exist on disk

So a healthy bulk run with N installs but 2 errored ones still
runs the command on the other N-2 and reports the skips in the
log.

### From the CLI

```bash
cd /usr/share/microweber/virtualmin-plugin

# Run on every install:
sudo -u root php artisan microweber:run-command 'cache:clear'

# Run on one install:
sudo -u root php artisan microweber:run-command 'composer:dump' --installation-id=42

# Dispatch async (off the supervisor queue) for a long-running batch:
sudo -u root php artisan microweber:run-command 'microweber:reload-database' --queue=true
```

---

## Reconciling drift: the scanner

When the dashboard's DB and the on-disk reality diverge — say,
someone manually `rm -rf`'d a `~/microweber/` or restored an old
backup that re-created one — you reconcile with:

```bash
cd /usr/share/microweber/virtualmin-plugin

# Discover what's on disk under /home/*/microweber, no DB writes:
sudo -u root php artisan microweber:scan-installations --dry-run

# Apply: insert missing installs, mark missing-on-disk rows as
# status=error so the Domains page surfaces them:
sudo -u root php artisan microweber:scan-installations --prune
```

The scanner walks `--home-root=/home` (override if your domains
live somewhere else), recognises an MW install by the same
`config/microweber.php` test that `is_mw_installed($d)` uses on
the plugin side, and reconciles row-by-row.

---

## Troubleshooting playbook

A small "what went wrong?" decision tree for the common cases.

### A domain was created but Microweber didn't auto-install

1. Check the plugin's webhook log:
   `/etc/webmin/virtualmin-microweber/webhook.log`
   (or wherever `$module_config_directory` points). Look for
   `[installed] ok domain=<dom>` for that domain.
2. If the line is there but the install is missing on disk, the
   `install-microweber.sh` shell script likely failed. Run it
   manually as root with the exact args the plugin used (visible
   in webmin's `webmin.log`) to see the error.
3. If the line shows `[installed] fail`, the webhook itself
   failed. Check the dashboard side:
   `tail /usr/share/microweber/virtualmin-plugin/storage/logs/laravel.log`
   for an HTTP 401 with a `reason=` field — that's your culprit.

### A bulk command did nothing for some installs

Skip messages live in the queue worker log:

```bash
sudo tail -100 /usr/share/microweber/virtualmin-plugin/storage/logs/queue-worker.log \
    | grep -E 'Skipping|failed for'
```

You'll see `Skipping <domain>: no system_username on record` or
`Skipping <domain>: install path missing <path>`. The Domains
page should show the same row as **Error** or **None**.

### Webhook keeps returning 401

Each rejection has a structured `reason` code in the response
body. Map it to a fix:

| `reason`                       | Fix                                                       |
|--------------------------------|-----------------------------------------------------------|
| `webhook_key_not_configured`   | Set `VIRTUALMIN_WEBHOOK_KEY` in dashboard `.env` and `php artisan config:cache` |
| `webhook_key_mismatch`         | Plugin's "Webhook key" Module Config doesn't match `.env` |
| `ip_not_allowed`               | Add the source IP to `VIRTUALMIN_WEBHOOK_ALLOWED_IPS`     |
| `timestamp_missing_or_invalid` | Plugin host's Perl is stripping the `X-Webhook-Timestamp` header — check Webmin proxies |
| `timestamp_skew_exceeded`      | Plugin host's clock drifted more than `VIRTUALMIN_WEBHOOK_MAX_SKEW` (default 300s) — fix NTP |
| `signature_missing`            | Older plugin version that pre-dates HMAC — upgrade        |
| `signature_algorithm_unsupported` | Plugin sent a non-`sha256=` prefix — upgrade            |
| `signature_mismatch`           | Body got mutated in flight (proxy rewriting?) or keys differ |

### A Microweber upgrade left some installs in a bad state

```bash
# Single install:
sudo -u root php artisan microweber:reinstall-installations --installation=42

# All installs (the same job microweber:download fires automatically):
sudo -u root php artisan microweber:reinstall-installations
```

### The dashboard itself is down

In order: nginx → php-fpm → supervisor.

```bash
sudo scripts/verify-dashboard-nginx.sh
sudo scripts/verify-dashboard-php-fpm.sh
sudo scripts/verify-dashboard-supervisor.sh
```

The first failing layer is your culprit. Each script prints
which check failed.

---

## Day-2 checklist

A weekly maintenance pass that takes about five minutes:

- [ ] Open **Server Status** — confirm "Needs attention" is 0.
- [ ] Run `microweber:scan-installations --dry-run` and check
      no surprises (no orphan installs, no unreachable rows).
- [ ] Run `microweber:download` if Microweber upstream has cut
      a release since you last checked.
- [ ] `tail -200 storage/logs/queue-worker.log` and skim for
      WARNING or ERROR — anything recurring is worth investigating.
- [ ] `tail -50 /var/log/nginx/microweber-dashboard-error.log`
      for the same.

---

## Where to read more

- [`docs/INSTALLATION.md`](INSTALLATION.md) — install + uninstall.
- [`PLAN/04-domain-lifecycle.md`](../PLAN/04-domain-lifecycle.md)
  — the full event flow from `virtualmin create-domain` to a
  populated `microweber_installations` row.
- [`PLAN/06-filament-ui.md`](../PLAN/06-filament-ui.md) — what
  each Filament page is for, and what changed from PhyrePanel.
- [`PLAN/07-shell-and-permissions.md`](../PLAN/07-shell-and-permissions.md)
  — why everything runs `sudo -u <domain user>` and how
  ownership is reset after each command.
- [`plugin/TEST_RESULTS.md`](../plugin/TEST_RESULTS.md) — the
  running record of what's been verified end-to-end (with
  reproduction recipes).

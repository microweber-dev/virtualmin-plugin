# virtualmin-microweber — Installation Guide

Step-by-step ops guide for installing the Microweber Virtualmin
plugin + dashboard on a Virtualmin 7.x host. Pairs with the
shorter quickstart in [README.md](../README.md) and the running
verification record in [`plugin/TEST_RESULTS.md`](../plugin/TEST_RESULTS.md).

> **Audience.** A sysadmin with root on a Virtualmin host. You're
> comfortable reading shell scripts, running `apt`/`dnf`, editing
> config files, and resolving the occasional firewall question.
> Everything here can be undone with `scripts/uninstall-microweber-manager.sh`
> + Webmin's "Webmin Modules → Delete" dialog.

---

## What you're about to install

```
┌─────────────────────────────┐  Virtualmin events                ┌────────────────────────────────┐
│ Virtualmin (Apache + Perl)  │ ────────────────────────────────▶ │ virtualmin-microweber plugin   │
│   /etc/webmin/...            │  feature_setup, feature_delete,   │ /usr/share/webmin/virtualmin-* │
└─────────────┬───────────────┘  feature_backup, feature_restore   └────────────────┬───────────────┘
              │                                                                    │
              │ HTTPS POST /api/virtualmin/webhook (HMAC-signed)                   │
              ▼                                                                    ▼
┌──────────────────────────────────────────────────┐         install-microweber.sh
│ Laravel dashboard at :8443                        │         shells out to:
│   /usr/share/microweber/virtualmin-plugin         │         /usr/share/microweber/latest/artisan
│   - nginx site (its OWN nginx, NOT Apache)        │         microweber:install
│   - dedicated PHP-FPM pool (root, www-data sock)  │
│   - supervisord (queue x2 + scheduler)            │
│   - dedicated MySQL DB                            │
└──────────────────────────────────────────────────┘
```

Two artefacts are deployed:

1. **The Webmin module** — `/usr/share/webmin/virtualmin-microweber/`
   on Debian/Ubuntu, `/usr/libexec/webmin/virtualmin-microweber/`
   on RHEL/AlmaLinux. Distributed as `dist/virtualmin-microweber-1.1.0.wbm.gz`.
2. **The dashboard** — Laravel app at
   `/usr/share/microweber/virtualmin-plugin/` running behind its
   own nginx on `:8443`. Installed by
   `scripts/install-microweber-manager.sh`.

The dashboard is the receiver for the webhooks the plugin emits.
You do not need both — you can run just the plugin (Microweber
gets installed on every new domain, no UI) or both (full admin
experience). Most operators install both.

---

## Prerequisites

- **Virtualmin 7.x** already installed and running, with at least
  one Virtualmin "plan" defined.
- **Root SSH** to the host.
- **Apache on :80/:443** (Virtualmin's default). Nothing else may
  bind to these ports — the install script's verification will
  refuse to proceed if it sees nginx already there.
- **Microweber's "shared tree"** at the path the dashboard
  expects (default `/usr/share/microweber/latest`). If it's
  missing, the dashboard will install but every domain creation
  will fail until you run `php artisan microweber:download` (see
  step 7).

OS support is matrix-tested on **Ubuntu 24.04 LTS** and
**AlmaLinux 9**. Other distros in the same families (Debian 12,
Rocky 9) should work but aren't pinned in CI.

| Tool                                        | Debian/Ubuntu              | RHEL/AlmaLinux            |
|---------------------------------------------|----------------------------|---------------------------|
| Webmin                                      | from Virtualmin's setup    | from Virtualmin's setup   |
| nginx                                       | `apt install nginx`        | `dnf install nginx`       |
| PHP 8.3+ (cli + fpm + sqlite3, mbstring,    | `apt install php-cli       | `dnf install php-cli      |
| xml, curl, zip, gd, intl, bcmath)           | php-fpm php-...`           | php-fpm php-...`          |
| Supervisor                                  | `apt install supervisor`   | `dnf install supervisor`  |
| MySQL/MariaDB CLI                           | comes with Virtualmin      | comes with Virtualmin     |
| Composer 2.x                                | `apt install composer`     | `dnf install composer`    |
| `tar`, `gzip`, `openssl`, `perl`, `curl`    | usually present            | usually present           |

The install script will install missing packages on its own; the
table above is what gets pulled in.

---

## Step 1 — Get the source on the host

```bash
sudo mkdir -p /opt/virtualmin-microweber
sudo chown -R $USER /opt/virtualmin-microweber
git clone https://github.com/<your-fork>/virtualmin-plugin.git /opt/virtualmin-microweber
cd /opt/virtualmin-microweber
```

You can also untar a release tarball into the same path. The
install scripts work from any source directory; pass
`--source=/your/path` if it's not the script's parent.

---

## Step 2 — Install the dashboard

```bash
sudo scripts/install-microweber-manager.sh
```

This is one command, but it does ten phases. The `[N/10]` log
prefixes track progress:

| Phase | What it does                                                                |
|-------|-----------------------------------------------------------------------------|
| 1/10  | Detects OS family (debian / rhel) + installs missing packages               |
| 2/10  | Generates a self-signed SSL cert at `/etc/nginx/ssl/microweber-virtualmin-plugin/` |
| 3/10  | Creates the dashboard app dir at `/usr/share/microweber/virtualmin-plugin`  |
| 4/10  | Opens firewall port `8443` (`ufw allow` or `firewall-cmd --add-port`)       |
| 5/10  | Installs `deploy/nginx/microweber-dashboard.conf` and reloads nginx          |
| 6/10  | Installs `deploy/php-fpm/microweber-dashboard.conf` + a systemd drop-in     |
|       | adding `-R` so the FPM pool can run as root, then restarts php-fpm           |
| 7/10  | Installs `deploy/supervisor/microweber-dashboard.conf` and starts the       |
|       | queue worker (x2) + scheduler programs                                      |
| 8/10  | Creates a MySQL database + user, generates a 32-char password, persists     |
|       | both into the dashboard `.env`                                              |
| 9/10  | rsync's the Laravel app from the source dir, runs `composer install`,       |
|       | `npm ci --include=dev && npm run build`, `php artisan key:generate`,        |
|       | `php artisan migrate --force`                                               |
| 10/10 | Prints an "Installation Complete" summary with the dashboard URL            |

You can override any of the install paths via env var — see the
top of `scripts/install-microweber-manager.sh`. Most operators
take the defaults.

### Panel theme (install and update)

Filament's stock CSS does not include Tailwind classes written in
this app. Phase 9 compiles `resources/css/filament/admin/theme.css`
into `public/build`. The host already has Node.js 22 (node v22.22.1 /
npm 9.2.0 on the current server). The script does not apt-install
Node, because the distro package is too old.

Re-running `scripts/install-microweber-manager.sh` is the update
path: it rsyncs the app and runs the same build.
`scripts/install.sh --with-dashboard` chains into that script, so a
plugin install that also deploys the dashboard builds the theme too.

`node_modules` and `public/build` are gitignored. A git pull does not
bring the CSS. After the code is in the deployed app directory
(default `/usr/share/microweber/virtualmin-plugin`), and after
`vendor/` exists:

```bash
npm ci --include=dev && npm run build
```

`--include=dev` is required. Vite and Tailwind are devDependencies,
and a plain `npm ci` on a host with `NODE_ENV=production` would skip
them. `npm ci` reads the committed `package-lock.json`. The theme CSS
imports Filament from `vendor/`, so Composer has to have run first.

### Environment overrides at a glance

```bash
# Examples — none of these are required.
sudo MW_APP_DIR=/srv/mw-dash      \
     MW_SHARED_DIR=/srv/mw-shared \
     MW_PHP_VERSION=8.4           \
     MW_DB_NAME=mwdash            \
     MW_DB_USER=mwdash            \
     scripts/install-microweber-manager.sh
```

### Verify the dashboard is up

After "Installation Complete", run the verifier suite. Each script
exits 0 on success and prints a colourful tick/cross tree:

```bash
sudo scripts/verify-dashboard-nginx.sh
sudo scripts/verify-dashboard-php-fpm.sh
sudo scripts/verify-dashboard-supervisor.sh
sudo scripts/verify-dashboard-queue-worker.sh
sudo scripts/verify-dashboard-scheduler.sh   # takes up to 90s (one tick window)
```

If any of them fail, fix the underlying issue before installing
the Webmin plugin. The plugin needs the dashboard webhook to be
reachable for its install/delete events to land.

### Browse the dashboard

`https://<your-host>:8443/admin` (the self-signed cert will
trigger a browser warning the first time). The Laravel app's
default credentials are written to
`/usr/share/microweber/virtualmin-plugin/.env` —
see `DB_PASSWORD` for the MySQL password the install script
generated. There's no Filament admin user out of the box; create one with our
`mw:make-admin` command from the deployed app dir (the orchestrator-
friendly companion to Filament's stock `make:filament-user` — accepts
flags + idempotent, so it works in CI / `--non-interactive` flows):

```bash
cd /usr/share/microweber/virtualmin-plugin
sudo -u root php artisan mw:make-admin
# or non-interactive:
sudo -u root php artisan mw:make-admin --email=ops@example.com --password='s3cr3t!'
```

---

## Step 3 — Build the Webmin plugin archive

```bash
scripts/package-plugin.sh
```

This produces three artefacts under `dist/`:

```
dist/virtualmin-microweber-1.1.0.wbm.gz         ← the plugin
dist/virtualmin-microweber-1.1.0.files.txt      ← contents listing
dist/virtualmin-microweber-1.1.0.wbm.gz.sha256  ← integrity checksum
```

It also runs the static validator (`scripts/validate-plugin.sh`)
end-to-end on both the source tree and the built archive — bash
syntax, perl syntax (with a WebminCore stub), required files
present, configs in parity. Any failure fails the build; a clean
run means the archive is safe to install.

---

## Step 4 — Install the plugin into Webmin

Three options. Use **A** if you have GUI access, **B** if you're SSHing,
**C** for a one-shot bootstrap from a release.

### A. Webmin GUI

1. Log into Webmin at `https://<host>:10000/`.
2. **Webmin → Webmin Configuration → Webmin Modules**.
3. **From uploaded file** → choose
   `dist/virtualmin-microweber-1.1.0.wbm.gz` from your local box.
4. Click **Install Module**.

### B. CLI

Webmin ships an `install-module.pl` helper:

```bash
sudo /usr/share/webmin/install-module.pl                    \
       /opt/virtualmin-microweber/dist/virtualmin-microweber-1.1.0.wbm.gz
# RHEL/AlmaLinux: /usr/libexec/webmin/install-module.pl ...
sudo systemctl restart webmin
```

### C. One-shot release bootstrap

Skips the package-build step entirely — fetches the latest
`.wbm.gz` from GitHub releases, verifies its SHA-256, untars it
into Webmin, registers it with Virtualmin, restarts webmin, and
runs the same verification suite the maintainer runs in CI:

```bash
curl -sSL https://raw.githubusercontent.com/boksiora/virtualmin-plugin/main/scripts/install.sh \
    | sudo bash
```

Useful flags:

| Flag                       | What it does                                            |
|----------------------------|---------------------------------------------------------|
| `--version=1.0.1`          | Pin a specific release instead of "latest"              |
| `--with-dashboard`         | After the plugin install, clone the repo into `/opt/virtualmin-microweber` and chain into `install-microweber-manager.sh` to stand up the dashboard |
| `--archive=/tmp/x.wbm.gz`  | Skip downloading and use a local file (e.g. an air-gapped install) |
| `--mirror=https://my.cdn`  | Fetch from a private mirror instead of GitHub releases  |
| `--skip-verify`            | Skip the SHA-256 check (use only if you really know what you're doing) |

Re-running is safe: if `<webmin_root>/virtualmin-microweber/`
already exists, it's moved to `*.backup.<timestamp>` before the
new tree lands. The `plugins=` registration is detected and not
duplicated.

### Register as a Virtualmin "plugin feature"

The plugin is now installed but Virtualmin doesn't know to call
it for new domains until you list it in
`/etc/webmin/virtual-server/config`:

```bash
# Append to the plugins= line, creating it if missing.
if grep -q '^plugins=' /etc/webmin/virtual-server/config; then
    sudo sed -i 's|^plugins=\(.*\)|plugins=\1 virtualmin-microweber|' \
        /etc/webmin/virtual-server/config
else
    echo 'plugins=virtualmin-microweber' | \
        sudo tee -a /etc/webmin/virtual-server/config
fi
sudo systemctl restart webmin
```

### Verify the plugin is registered

```bash
sudo scripts/verify-plugin-registration.sh
```

It checks the module dir, every required file's perl/bash
syntax, the `plugins=` registration, the webmin service, and
asks `virtualmin list-features` whether the feature is visible.

---

## Step 5 — Paste the webhook key into the plugin

The plugin posts to the dashboard's
`POST /api/virtualmin/webhook` endpoint, signed with HMAC-SHA256
of `<timestamp>.<body>` using a shared key. Both ends must agree
on:

- **the URL** — `https://<dashboard-host>:8443/api/virtualmin/webhook`
- **the secret key**
- **the IP the plugin will be calling from** (allowlisted on
  the dashboard side)

The dashboard side is already set up: `install-microweber-manager.sh`
generated a 64-hex `VIRTUALMIN_WEBHOOK_KEY` for you, wrote it
into `/usr/share/microweber/virtualmin-plugin/.env` (chmod 0600,
owned by root), and seeded `VIRTUALMIN_WEBHOOK_ALLOWED_IPS=127.0.0.1,::1`
+ `VIRTUALMIN_WEBHOOK_MAX_SKEW=300`. **Do not run
`openssl rand -hex 32` and overwrite the value** — the
config cache + supervisor workers were primed against the
generated key, and a duplicate value would just rotate it
mid-install.

### Read the key back

The install summary intentionally does not echo the secret (so
a `tee install.log` / CI artifact won't leak it). Pull it from
`.env` at a private terminal:

```bash
sudo grep '^VIRTUALMIN_WEBHOOK_KEY=' /usr/share/microweber/virtualmin-plugin/.env \
    | cut -d= -f2-
```

Or use the installer's read-only flag (idempotent, safe to call
from Ansible / Terraform `remote-exec`):

```bash
sudo /opt/virtualmin-microweber/scripts/install-microweber-manager.sh --print-key-only
```

### Paste it into Webmin

Webmin → **Microweber CMS Manager → Module Config**, fill in:

| Setting               | Value                                                       |
|-----------------------|-------------------------------------------------------------|
| Dashboard URL         | `https://localhost:8443` (or the public DNS of the host)    |
| Webhook key           | the value you just read out of `.env`                       |
| Webhook path          | `/api/virtualmin/webhook` (default — leave it)              |
| Webhook timeout       | `5` seconds                                                 |
| Default install type  | `symlink` (recommended) or `standalone`                     |
| Default DB driver     | `sqlite` (recommended) or `mysql`                           |

Save. The next domain you create will fire its first webhook.

### Rotating the key later

If you need to rotate (suspected leak, scheduled rotation,
unprivate terminal at install time):

```bash
sudo sed -i "s|^VIRTUALMIN_WEBHOOK_KEY=.*|VIRTUALMIN_WEBHOOK_KEY=$(openssl rand -hex 32)|" \
    /usr/share/microweber/virtualmin-plugin/.env
sudo -u root php /usr/share/microweber/virtualmin-plugin/artisan config:cache
sudo supervisorctl restart microweber:*
```

Then re-paste the new value into the plugin's Module Config.

---

## Step 6 — Test the round-trip on a throwaway domain

```bash
sudo scripts/test-plugin-on-target.sh test.example.com
```

The script:
1. Creates `test.example.com` in Virtualmin with the
   Microweber feature enabled.
2. Asserts `~/microweber` is created with the right ownership.
3. Asserts `public_html → microweber/public` symlink.
4. Asserts the scan helper picks it up.
5. Deletes the domain and asserts cleanup.

A green summary at the end means the entire pipeline is wired up
correctly. The dashboard should also show a new
`MicroweberInstallation` row at
`https://<host>:8443/admin/microweber/installations`.

---

## Step 7 — Download the shared Microweber tree

If `/usr/share/microweber/latest/artisan` doesn't already exist
(fresh host), kick the downloader from the dashboard:

```bash
cd /usr/share/microweber/virtualmin-plugin
sudo -u root php artisan microweber:download
# → "microweber:download dispatched to queue"
```

The supervisor queue worker will pull the latest core, modules
and templates from upstream. This can take several minutes on a
cold cache. Watch progress:

```bash
sudo tail -f /usr/share/microweber/virtualmin-plugin/storage/logs/queue-worker.log
```

When it finishes, every existing install gets the
`microweber:reinstall-installations` artisan command run against
it automatically (whitelabel + env vars get re-applied too).

---

## Common gotchas

| Symptom                                       | Cause / fix                                                                  |
|-----------------------------------------------|------------------------------------------------------------------------------|
| `php-fpm: pool microweber-dashboard please specify user and group other than root` | Missing `-R` drop-in. Re-run `install-microweber-manager.sh`; it installs `/etc/systemd/system/<unit>.service.d/microweber-allow-root.conf`. |
| nginx `bind() to :8443 failed`                | Something else owns :8443. `ss -tlnp | grep 8443` to find it; the dashboard config refuses to listen anywhere else by design. |
| Webhook 401 with `reason=ip_not_allowed`      | Add the plugin's IP to `VIRTUALMIN_WEBHOOK_ALLOWED_IPS` in `.env`, then `php artisan config:cache`. |
| Webhook 401 with `reason=signature_mismatch`  | Webhook key in plugin Module Config and `.env` don't match. |
| Webhook 401 with `reason=timestamp_skew_exceeded` | Plugin host's clock is more than `VIRTUALMIN_WEBHOOK_MAX_SKEW` seconds off the dashboard. Run `chronyc tracking` / `timedatectl status`. |
| Domain create succeeds but no `~/microweber/` | Shared tree missing or empty. Run `php artisan microweber:download` from the dashboard, then re-create the domain. |
| Filament dashboard won't load                 | Run `sudo scripts/verify-dashboard-nginx.sh` + `php-fpm` + `supervisor`. The first failure tells you which layer broke. |

---

## Uninstalling

```bash
# 1. Remove the dashboard
sudo scripts/uninstall-microweber-manager.sh           # keeps the MySQL DB
sudo scripts/uninstall-microweber-manager.sh --drop-database   # removes it too

# 2. Remove the Webmin plugin
sudo /usr/share/webmin/delete-module.pl virtualmin-microweber
# RHEL: /usr/libexec/webmin/delete-module.pl ...
sudo systemctl restart webmin

# 3. (Optional) Strip the plugins= line in /etc/webmin/virtual-server/config
sudo sed -i 's| virtualmin-microweber||' /etc/webmin/virtual-server/config
```

The uninstall script preserves the customer-side state by
default — `/home/*/microweber/` install trees on existing
domains are untouched. To remove those, delete the domains via
Virtualmin first (which fires the plugin's `feature_delete` and
runs the cleanup script).

---

## Optional — dev mode via symlink

If you're hacking on the dashboard itself (not just operating
it), the deployed copy at `/usr/share/microweber/virtualmin-plugin`
can be a **symlink** back to a working git checkout so edits land
in production immediately without `sudo cp` round-trips:

```bash
# Stop services, back up the deployed dir, symlink in place
sudo supervisorctl stop microweber:*
sudo mv /usr/share/microweber/virtualmin-plugin{,.bak.$(date +%Y%m%d)}
sudo mv /usr/share/webmin/virtualmin-microweber{,.bak.$(date +%Y%m%d)}
sudo ln -s /path/to/git/checkout /usr/share/microweber/virtualmin-plugin
sudo ln -s /path/to/git/checkout/plugin /usr/share/webmin/virtualmin-microweber

# Add the dev path to FPM open_basedir (nginx forwards
# $realpath_root, which resolves through the symlink)
sudo sed -i 's|^php_admin_value\[open_basedir\] = /usr/share/microweber:/home:/tmp|php_admin_value[open_basedir] = /usr/share/microweber:/home:/path/to/git/checkout:/tmp|' \
    /etc/php/8.4/fpm/pool.d/microweber-dashboard.conf

# Preserve the live .env into the dev tree (gitignored), reload
sudo cp /usr/share/microweber/virtualmin-plugin.bak.*/​.env /path/to/git/checkout/.env
sudo systemctl reload php8.4-fpm
sudo supervisorctl start microweber:*
```

After the swap: every `Edit` to a file in the git checkout is
**immediately** the running production code. Reload php-fpm and
restart the queue workers when class-file edits land
(opcache + worker class cache).

Roll back: `rm` the symlinks, `mv` the backup dirs back.

---

## Where to go next

- [`docs/USER_GUIDE.md`](USER_GUIDE.md) — admin user guide for the
  Filament dashboard, including troubleshooting playbook + day-2
  checklist.
- [`docs/RELEASE.md`](RELEASE.md) — manual release recipe AND the
  GitHub-Actions CI workflow that builds + uploads the .wbm.gz
  via FTP on every published release.
- [`PLAN/02-virtualmin-plugin.md`](../PLAN/02-virtualmin-plugin.md)
  — internal architecture of the Perl plugin if you need to debug
  a hook.
- [`PLAN/09-deployment.md`](../PLAN/09-deployment.md) — the
  detailed reference for every nginx / FPM / supervisor file the
  install script writes.
- [`plugin/TEST_RESULTS.md`](../plugin/TEST_RESULTS.md) — what's
  been verified end-to-end and how to reproduce it locally.

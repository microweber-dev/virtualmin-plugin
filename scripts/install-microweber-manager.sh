#!/usr/bin/env bash
# install-microweber-manager.sh
# Installs the Microweber Virtualmin Plugin dashboard (Laravel app) at
# /usr/share/microweber/virtualmin-plugin, along with Nginx on port 8443,
# a dedicated PHP-FPM pool, and a Supervisor-managed queue worker and
# scheduler.
#
# Run as root on a Virtualmin server.
#
# Usage:
#   sudo ./install-microweber-manager.sh [--source=/path/to/repo] [flags]
#
# Flags:
#   --source=PATH       repo to deploy from (default: script's parent dir)
#   --non-interactive   no-op today; declares the operator's intent so a
#                       future prompt can short-circuit cleanly. Safe for
#                       Ansible / Terraform `remote-exec` / GH Actions.
#   --print-key-only    print the VIRTUALMIN_WEBHOOK_KEY from the
#                       already-installed dashboard's .env to stdout
#                       and exit 0. Nothing else runs. Designed for
#                       orchestrators that need the secret AFTER an
#                       install (e.g. to push it into a Webmin module
#                       config without re-running the whole installer).
#                       Exits 1 if .env is missing or has no key.
#   -h, --help          show this header and exit
#
# Environment overrides:
#   MW_APP_DIR      — where to deploy the Laravel app (default: /usr/share/microweber/virtualmin-plugin)
#   MW_SHARED_DIR   — shared MW path (default: /usr/share/microweber/latest)
#   MW_PHP_VERSION  — PHP major.minor used for FPM pool path (default: 8.3)
#   MW_DB_NAME      — MySQL DB name (default: microweber_manager)
#   MW_DB_USER      — MySQL user (default: microweber_plugin)
#   MW_SOURCE_DIR   — path to repository source (default: script parent directory)

set -euo pipefail

# ---------------------------------------------------------------
# Constants
# ---------------------------------------------------------------
readonly MW_APP_DIR="${MW_APP_DIR:-/usr/share/microweber/virtualmin-plugin}"
readonly MW_SHARED_DIR="${MW_SHARED_DIR:-/usr/share/microweber/latest}"
readonly MW_PHP_VERSION="${MW_PHP_VERSION:-8.3}"
readonly MW_DB_NAME="${MW_DB_NAME:-microweber_manager}"
readonly MW_DB_USER="${MW_DB_USER:-microweber_plugin}"
readonly MW_NGINX_SSL_DIR="/etc/nginx/ssl/microweber-virtualmin-plugin"
readonly MW_NGINX_PORT="8443"
readonly MW_FPM_POOL="microweber-dashboard"

# Source directory defaults to the parent of this script.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
readonly DEFAULT_SOURCE_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"

# ---------------------------------------------------------------
# Argument parsing
# ---------------------------------------------------------------
SOURCE_DIR="${MW_SOURCE_DIR:-$DEFAULT_SOURCE_DIR}"
NON_INTERACTIVE=0
PRINT_KEY_ONLY=0
for arg in "$@"; do
    case "$arg" in
        --source=*)
            SOURCE_DIR="${arg#*=}"
            ;;
        --non-interactive)
            NON_INTERACTIVE=1
            ;;
        --print-key-only)
            PRINT_KEY_ONLY=1
            ;;
        -h|--help)
            sed -n '1,40p' "$0"
            exit 0
            ;;
        *)
            echo "Unknown argument: $arg" >&2
            exit 1
            ;;
    esac
done

# --print-key-only: short-circuit before any provisioning. Read the
# webhook key from the existing dashboard's .env and emit only that
# value to stdout (no decoration), so an orchestrator can capture it
# with `KEY=$(install-microweber-manager.sh --print-key-only)`.
if [[ $PRINT_KEY_ONLY -eq 1 ]]; then
    [[ $EUID -eq 0 ]] || {
        echo "must be run as root to read $MW_APP_DIR/.env" >&2
        exit 1
    }
    env_file="$MW_APP_DIR/.env"
    if [[ ! -f "$env_file" ]]; then
        echo "no .env at $env_file — run the installer first" >&2
        exit 1
    fi
    key=$(grep '^VIRTUALMIN_WEBHOOK_KEY=' "$env_file" | cut -d= -f2-)
    if [[ -z "$key" ]]; then
        echo "VIRTUALMIN_WEBHOOK_KEY not set in $env_file" >&2
        exit 1
    fi
    printf '%s\n' "$key"
    exit 0
fi

# ---------------------------------------------------------------
# Logging helpers
# ---------------------------------------------------------------
log() { printf '\033[1;34m[%s]\033[0m %s\n' "$(date +%H:%M:%S)" "$*"; }
err() { printf '\033[1;31m[ERROR]\033[0m %s\n' "$*" >&2; }
die() { err "$*"; exit 1; }

# Ubuntu 26.04 apache2 ships ProtectHome=read-only, so every site
# under /home returns 500 "Read-only file system". Same drop-in as
# scripts/install.sh (kept inline because install.sh is curl|bash
# and cannot source this file).
apply_apache_protecthome() {
    local dropin="${MW_APACHE_PROTECTHOME_DROPIN:-/etc/systemd/system/apache2.service.d/override.conf}"
    local dir changed=0
    dir="$(dirname "$dropin")"
    if [[ -f "$dropin" ]] && grep -qE '^[[:space:]]*ProtectHome=false[[:space:]]*$' "$dropin"; then
        log "apache2 ProtectHome=false already set ($dropin)"
        return 0
    fi
    mkdir -p "$dir" || { log "Could not create $dir — skipping ProtectHome drop-in"; return 0; }
    if [[ ! -f "$dropin" ]]; then
        printf '%s\n' '[Service]' 'ProtectHome=false' > "$dropin" \
            || { log "Could not write $dropin — skipping ProtectHome drop-in"; return 0; }
        changed=1
    else
        printf '\n%s\n' '[Service]' 'ProtectHome=false' >> "$dropin" \
            || { log "Could not update $dropin — skipping ProtectHome drop-in"; return 0; }
        changed=1
    fi
    log "apache2 ProtectHome=false written to $dropin"
    if [[ "$changed" -eq 1 && "$dropin" == "/etc/systemd/system/apache2.service.d/override.conf" ]]; then
        if command -v systemctl >/dev/null 2>&1; then
            systemctl daemon-reload || log "systemctl daemon-reload failed (non-fatal)"
            systemctl try-restart apache2 || log "apache2 try-restart failed (non-fatal)"
        fi
    fi
}

# ---------------------------------------------------------------
# Guards
# ---------------------------------------------------------------
[[ $EUID -eq 0 ]] || die "This script must be run as root (use sudo)."

log "Applying apache2 ProtectHome=false drop-in"
apply_apache_protecthome

if [[ ! -d "$SOURCE_DIR" ]]; then
    die "Source directory does not exist: $SOURCE_DIR"
fi

if [[ ! -d "$SOURCE_DIR/deploy" ]]; then
    die "Source does not contain a deploy/ directory: $SOURCE_DIR/deploy"
fi

# ---------------------------------------------------------------
# OS detection
# ---------------------------------------------------------------
OS_FAMILY=""
if [[ -f /etc/os-release ]]; then
    # shellcheck disable=SC1091
    . /etc/os-release
    case "${ID:-}${ID_LIKE:-}" in
        *debian*|*ubuntu*) OS_FAMILY="debian" ;;
        *rhel*|*centos*|*fedora*|*rocky*|*almalinux*) OS_FAMILY="rhel" ;;
    esac
fi
[[ -n "$OS_FAMILY" ]] || die "Unsupported OS. Expected Debian/Ubuntu or RHEL family."

log "Detected OS family: $OS_FAMILY"

# ---------------------------------------------------------------
# 1. Install system packages
# ---------------------------------------------------------------
log "[1/10] Installing system packages..."
if [[ "$OS_FAMILY" == "debian" ]]; then
    export DEBIAN_FRONTEND=noninteractive
    apt-get update -y
    apt-get install -y \
        nginx supervisor openssl \
        "php${MW_PHP_VERSION}-fpm" "php${MW_PHP_VERSION}-cli" "php${MW_PHP_VERSION}-mysql" \
        "php${MW_PHP_VERSION}-mbstring" "php${MW_PHP_VERSION}-xml" "php${MW_PHP_VERSION}-curl" \
        "php${MW_PHP_VERSION}-zip" "php${MW_PHP_VERSION}-gd" "php${MW_PHP_VERSION}-intl" \
        "php${MW_PHP_VERSION}-bcmath" "php${MW_PHP_VERSION}-sqlite3" \
        composer git curl ca-certificates
    FPM_POOL_DIR="/etc/php/${MW_PHP_VERSION}/fpm/pool.d"
    FPM_SERVICE="php${MW_PHP_VERSION}-fpm"
    NGINX_SITES_AVAILABLE="/etc/nginx/sites-available"
    NGINX_SITES_ENABLED="/etc/nginx/sites-enabled"
else
    dnf install -y epel-release || true
    dnf install -y \
        nginx supervisor openssl \
        php-fpm php-cli php-pdo php-mysqlnd php-mbstring php-xml php-curl \
        php-zip php-gd php-intl php-bcmath \
        composer git curl ca-certificates
    FPM_POOL_DIR="/etc/php-fpm.d"
    FPM_SERVICE="php-fpm"
    NGINX_SITES_AVAILABLE="/etc/nginx/conf.d"
    NGINX_SITES_ENABLED=""
fi

# ---------------------------------------------------------------
# 2. Disable Nginx default site (port 80/443 belong to Apache!)
# ---------------------------------------------------------------
log "[2/10] Disabling Nginx default site (ports 80/443 are Apache's)..."
if [[ "$OS_FAMILY" == "debian" ]]; then
    rm -f /etc/nginx/sites-enabled/default
else
    rm -f /etc/nginx/conf.d/default.conf
fi

# Remove any `server {}` block from main nginx.conf that listens on 80/443.
# We comment out the entire default server block non-destructively.
if grep -qE 'listen\s+(80|443)\b' /etc/nginx/nginx.conf; then
    log "  Backing up /etc/nginx/nginx.conf → /etc/nginx/nginx.conf.bak"
    cp -n /etc/nginx/nginx.conf /etc/nginx/nginx.conf.bak
    # Comment out any default server {} blocks that bind to 80/443.
    python3 - <<'PY' /etc/nginx/nginx.conf
import re, sys
path = sys.argv[1]
with open(path) as f:
    text = f.read()

# Find top-level `server { ... }` blocks containing `listen 80` or `listen 443`.
def strip_default_servers(src: str) -> str:
    out = []
    i = 0
    while i < len(src):
        m = re.search(r'\bserver\s*\{', src[i:])
        if not m:
            out.append(src[i:])
            break
        start = i + m.start()
        out.append(src[i:start])
        # Find matching closing brace.
        depth = 0
        j = start
        while j < len(src):
            if src[j] == '{':
                depth += 1
            elif src[j] == '}':
                depth -= 1
                if depth == 0:
                    j += 1
                    break
            j += 1
        block = src[start:j]
        if re.search(r'\blisten\s+(\[::\]:)?(80|443)\b', block):
            out.append('# [microweber-install] commented out default server block\n')
            out.append('\n'.join('# ' + line for line in block.splitlines()))
            out.append('\n')
        else:
            out.append(block)
        i = j
    return ''.join(out)

with open(path, 'w') as f:
    f.write(strip_default_servers(text))
PY
fi

# ---------------------------------------------------------------
# 3. Directories
# ---------------------------------------------------------------
log "[3/10] Creating directories..."
mkdir -p "$MW_APP_DIR" "$MW_SHARED_DIR" "$MW_NGINX_SSL_DIR" /run/php

# ---------------------------------------------------------------
# 4. Self-signed SSL certificate (only if missing)
# ---------------------------------------------------------------
log "[4/10] Generating SSL certificate (self-signed)..."
if [[ ! -f "$MW_NGINX_SSL_DIR/server.crt" ]]; then
    openssl req -x509 -nodes -days 3650 \
        -newkey rsa:2048 \
        -keyout "$MW_NGINX_SSL_DIR/server.key" \
        -out "$MW_NGINX_SSL_DIR/server.crt" \
        -subj "/C=US/ST=State/L=City/O=Microweber/CN=$(hostname -f 2>/dev/null || hostname)" 2>/dev/null
    chmod 600 "$MW_NGINX_SSL_DIR/server.key"
    chmod 644 "$MW_NGINX_SSL_DIR/server.crt"
else
    log "  SSL certificate already present — skipping"
fi

# ---------------------------------------------------------------
# 5. Nginx site config
# ---------------------------------------------------------------
log "[5/10] Installing Nginx config..."
install -m 0644 "$SOURCE_DIR/deploy/nginx/microweber-dashboard.conf" \
    "$NGINX_SITES_AVAILABLE/microweber-dashboard.conf"

if [[ -n "$NGINX_SITES_ENABLED" ]]; then
    ln -sf "$NGINX_SITES_AVAILABLE/microweber-dashboard.conf" \
           "$NGINX_SITES_ENABLED/microweber-dashboard"
fi

nginx -t
systemctl enable --now nginx
systemctl reload nginx

# ---------------------------------------------------------------
# 6. PHP-FPM pool
# ---------------------------------------------------------------
log "[6/10] Installing PHP-FPM pool..."
install -m 0644 "$SOURCE_DIR/deploy/php-fpm/microweber-dashboard.conf" \
    "$FPM_POOL_DIR/microweber-dashboard.conf"

# The pool runs as user=root so the dashboard can shell out to the
# `virtualmin` CLI. PHP-FPM refuses to start a root pool unless the
# master is launched with -R, so add a systemd drop-in that re-issues
# the unit's ExecStart with -R appended. Without this the pool fails
# with "please specify user and group other than root".
FPM_DROPIN_DIR="/etc/systemd/system/${FPM_SERVICE}.service.d"
install -d -m 0755 "$FPM_DROPIN_DIR"
ORIG_EXECSTART=$(systemctl cat "$FPM_SERVICE" 2>/dev/null \
    | awk -F= '/^ExecStart=/{sub(/^ExecStart=/, ""); print; exit}')
if [[ -z "$ORIG_EXECSTART" ]]; then
    err "Could not read ExecStart from ${FPM_SERVICE}.service"
    exit 1
fi
cat >"$FPM_DROPIN_DIR/microweber-allow-root.conf" <<EOF
# Installed by virtualmin-microweber install-microweber-manager.sh.
# Adds -R so the [microweber-dashboard] pool can run as user=root.
[Service]
ExecStart=
ExecStart=${ORIG_EXECSTART} -R
EOF

# Restart after the pool file is copied so a re-run applies
# open_basedir and the other php_admin_value settings.
# Debian unit is php${MW_PHP_VERSION}-fpm; RHEL is php-fpm.
systemctl daemon-reload
systemctl enable --now "$FPM_SERVICE"
systemctl restart "$FPM_SERVICE"

# ---------------------------------------------------------------
# 7. Supervisor
# ---------------------------------------------------------------
log "[7/10] Installing Supervisor config..."
install -d /etc/supervisor/conf.d
install -m 0644 "$SOURCE_DIR/deploy/supervisor/microweber-dashboard.conf" \
    /etc/supervisor/conf.d/microweber-dashboard.conf

systemctl enable --now supervisor 2>/dev/null || systemctl enable --now supervisord 2>/dev/null || true

# ---------------------------------------------------------------
# 8. Dashboard database — MySQL if available, else fall back to SQLite
# ---------------------------------------------------------------
log "[8/10] Provisioning dashboard database..."
MW_DB_DRIVER="mysql"
MW_DB_PASS=""
MW_DB_SQLITE_PATH="${MW_APP_DIR}/database/database.sqlite"

if command -v mysql >/dev/null 2>&1; then
    # Reuse existing password if a previous install already wrote one.
    if [[ -f "$MW_APP_DIR/.env" ]] && grep -q '^DB_PASSWORD=' "$MW_APP_DIR/.env"; then
        MW_DB_PASS=$(grep '^DB_PASSWORD=' "$MW_APP_DIR/.env" | cut -d= -f2-)
        log "  Reusing existing DB password from .env"
    else
        MW_DB_PASS="$(openssl rand -base64 24 | tr -d '/+=' | head -c 32)"
    fi

    if mysql -e "CREATE DATABASE IF NOT EXISTS \`${MW_DB_NAME}\`;" 2>/dev/null \
       && mysql -e "CREATE USER IF NOT EXISTS '${MW_DB_USER}'@'127.0.0.1' IDENTIFIED BY '${MW_DB_PASS}';" \
       && mysql -e "ALTER USER '${MW_DB_USER}'@'127.0.0.1' IDENTIFIED BY '${MW_DB_PASS}';" \
       && mysql -e "GRANT ALL PRIVILEGES ON \`${MW_DB_NAME}\`.* TO '${MW_DB_USER}'@'127.0.0.1';" \
       && mysql -e "FLUSH PRIVILEGES;"
    then
        log "  MySQL database $MW_DB_NAME ready"
    else
        err "  mysql CLI present but DDL failed — falling back to SQLite"
        MW_DB_DRIVER="sqlite"
    fi
else
    err "  mysql CLI not found — falling back to SQLite at $MW_DB_SQLITE_PATH"
    MW_DB_DRIVER="sqlite"
fi

if [[ "$MW_DB_DRIVER" == "sqlite" ]]; then
    install -d "${MW_APP_DIR}/database"
    : > "$MW_DB_SQLITE_PATH"
    chown root:root "$MW_DB_SQLITE_PATH"
    chmod 0664      "$MW_DB_SQLITE_PATH"
    MW_DB_PASS=""    # not used by sqlite
    log "  SQLite database initialised at $MW_DB_SQLITE_PATH"
fi

# ---------------------------------------------------------------
# 9. Deploy Laravel app
# ---------------------------------------------------------------
log "[9/10] Deploying Laravel dashboard to $MW_APP_DIR..."

# Copy sources. We rsync to handle re-runs gracefully.
if command -v rsync >/dev/null 2>&1; then
    rsync -a --delete \
        --exclude='.git' --exclude='node_modules' --exclude='vendor' \
        --exclude='storage/framework/cache' --exclude='storage/framework/sessions' \
        --exclude='storage/framework/views' --exclude='.env' \
        "$SOURCE_DIR"/ "$MW_APP_DIR"/
else
    cp -a "$SOURCE_DIR"/. "$MW_APP_DIR"/
fi

cd "$MW_APP_DIR"

# Composer — apt/dnf phase 1 should have installed it; hard-fail if not.
command -v composer >/dev/null 2>&1 || {
    err "composer not on PATH after phase 1 — install it manually and re-run"
    exit 1
}

# Stage `.env` and storage/cache dirs BEFORE `composer install` runs
# Laravel's post-autoload-dump (which calls `package:discover` and
# needs both .env to read APP_KEY and storage/framework/{cache,
# views,sessions} to write compiled views).
if [[ ! -f .env ]]; then
    if [[ -f .env.example ]]; then
        cp .env.example .env
    else
        : > .env
    fi
fi
install -d -m 0775 \
    storage/app                           \
    storage/framework/cache/data          \
    storage/framework/sessions            \
    storage/framework/views               \
    storage/logs                          \
    bootstrap/cache

# Wipe any rsync'd cache/packages from the source tree — those reference
# dev-only providers (Pail, Faker) that --no-dev intentionally omits.
# Composer's package:discover post-autoload-dump rebuilds them cleanly
# from the installed (no-dev) vendor tree.
rm -f bootstrap/cache/packages.php \
      bootstrap/cache/services.php \
      bootstrap/cache/config.php   \
      bootstrap/cache/routes-v7.php \
      bootstrap/cache/events.php

if [[ -f composer.json ]]; then
    # --no-scripts on the first pass: storage perms + .env DB rewrite
    # below need to land before package:discover boots Laravel.
    composer install --no-dev --optimize-autoloader --no-interaction --no-scripts
fi

# Helper: idempotent KEY=VALUE upsert into .env
set_env() {
    local key="$1" val="$2"
    if grep -qE "^${key}=" .env; then
        # Use a sentinel delimiter unlikely to appear in webhook keys / passwords.
        sed -i "s|^${key}=.*|${key}=${val}|" .env
    else
        printf '%s=%s\n' "$key" "$val" >> .env
    fi
}

# Patch DB credentials based on the driver the previous step picked.
if [[ "$MW_DB_DRIVER" == "mysql" && -n "$MW_DB_PASS" ]]; then
    set_env DB_CONNECTION mysql
    set_env DB_HOST       127.0.0.1
    set_env DB_PORT       3306
    set_env DB_DATABASE   "$MW_DB_NAME"
    set_env DB_USERNAME   "$MW_DB_USER"
    set_env DB_PASSWORD   "$MW_DB_PASS"
else
    # SQLite fallback — point Laravel at the file we initialised earlier.
    set_env DB_CONNECTION sqlite
    set_env DB_DATABASE   "$MW_DB_SQLITE_PATH"
    # Comment out the now-unused mysql-only knobs so `php artisan` doesn't
    # complain about empty values.
    sed -i 's|^DB_HOST=.*|# DB_HOST= (sqlite, unused)|'     .env || true
    sed -i 's|^DB_PORT=.*|# DB_PORT= (sqlite, unused)|'     .env || true
    sed -i 's|^DB_USERNAME=.*|# DB_USERNAME= (sqlite, unused)|' .env || true
    sed -i 's|^DB_PASSWORD=.*|# DB_PASSWORD= (sqlite, unused)|' .env || true
fi

# Generate the webhook HMAC key once, persist it into .env, and surface
# it in the install summary so the operator can paste it into the
# Webmin plugin's Module Config.
if grep -qE '^VIRTUALMIN_WEBHOOK_KEY=.+' .env; then
    MW_WEBHOOK_KEY=$(grep '^VIRTUALMIN_WEBHOOK_KEY=' .env | cut -d= -f2-)
    log "  Reusing existing VIRTUALMIN_WEBHOOK_KEY from .env"
else
    MW_WEBHOOK_KEY="$(openssl rand -hex 32)"
    set_env VIRTUALMIN_WEBHOOK_KEY        "$MW_WEBHOOK_KEY"
    log "  Generated 64-hex VIRTUALMIN_WEBHOOK_KEY"
fi
# Lock the webhook to localhost by default — the Perl plugin runs on
# the same host. The operator can broaden this later in .env.
if ! grep -qE '^VIRTUALMIN_WEBHOOK_ALLOWED_IPS=.+' .env; then
    set_env VIRTUALMIN_WEBHOOK_ALLOWED_IPS '127.0.0.1,::1'
fi
if ! grep -qE '^VIRTUALMIN_WEBHOOK_MAX_SKEW=.+' .env; then
    set_env VIRTUALMIN_WEBHOOK_MAX_SKEW   300
fi

# Generate app key if missing
if ! grep -qE '^APP_KEY=base64:' .env; then
    php artisan key:generate --force
fi

# Now that .env has APP_KEY + DB and storage dirs are present, run
# the post-autoload-dump scripts we deferred above. This is what
# fires Laravel's package:discover for the Filament + microweber
# packages and rebuilds the optimised autoloader.
composer dump-autoload --optimize --no-interaction

# Migrations
php artisan migrate --force || err "Migrations failed — will need manual intervention"

# Publish vendor assets — Filament + Livewire ship their own CSS/JS
# under public/css/, public/js/, public/fonts/. Without this step the
# admin login page renders unstyled (HTTP 404 on every asset URL) and
# Livewire wires never connect, so the UI is dead even though Laravel
# itself is up.
php artisan filament:assets || err "filament:assets failed — UI will render without styles"

# Filament's published CSS is Tailwind source(none). Utility classes in
# the custom pages only exist after this Vite build writes public/build.
# Re-running this script is the update path (rsync above, then this).
# scripts/install.sh --with-dashboard chains in here, so that path
# builds the theme too. Node.js 22 is already on the host — do not
# apt-install the distro nodejs package. vendor/filament must exist
# first because the theme CSS imports it.
command -v npm >/dev/null 2>&1 || die "npm is not on PATH. Install Node.js 22 (this host uses node v22 / npm 9) and re-run. Without public/build the admin panel cannot load its theme."
command -v node >/dev/null 2>&1 || die "node is not on PATH. Install Node.js 22 and re-run."
[[ -f package-lock.json ]] || die "package-lock.json is missing in ${MW_APP_DIR} — npm ci cannot install the panel theme."
[[ -d vendor/filament ]] || die "vendor/filament is missing. composer install must succeed before npm run build."
log "  Building the Filament panel theme (npm ci --include=dev && npm run build)..."
# Vite and Tailwind live in devDependencies. NODE_ENV=production would
# make a plain `npm ci` skip them, and the panel would have no theme.
npm ci --include=dev || die "npm ci failed — the admin panel theme dependencies were not installed."
npm run build || die "npm run build failed — public/build is missing and the admin panel will not load its theme."

# Optimize
php artisan config:cache || true
php artisan route:cache || true
php artisan view:cache || true

# Permissions
chown -R root:root "$MW_APP_DIR"
find "$MW_APP_DIR" -type d -exec chmod 755 {} +
find "$MW_APP_DIR" -type f -exec chmod 644 {} +
chmod -R 775 "$MW_APP_DIR/storage" "$MW_APP_DIR/bootstrap/cache"
chmod +x "$MW_APP_DIR/artisan" 2>/dev/null || true

# Lock down secrets after the broad `find … -exec chmod 644` above.
# `.env` now contains DB_PASSWORD + VIRTUALMIN_WEBHOOK_KEY (per Phase
# 13); leaving it world-readable on a shared Virtualmin host means
# every customer with shell access can `cat` the dashboard's secrets.
# 0600 keeps it root-only — PHP-FPM also runs as root, so the
# dashboard can still read it.
if [[ -f "$MW_APP_DIR/.env" ]]; then
    chmod 0600 "$MW_APP_DIR/.env"
    chown root:root "$MW_APP_DIR/.env"
fi

# Start supervisor processes
supervisorctl reread
supervisorctl update
supervisorctl start microweber:* 2>/dev/null || true

systemctl restart "$FPM_SERVICE"

# ---------------------------------------------------------------
# 9b. Seed the shared Microweber tree (best-effort, async)
# ---------------------------------------------------------------
# install-microweber.sh on every domain create asserts that
# /usr/share/microweber/latest/artisan exists. If we leave the
# directory empty, every Virtualmin domain create fails. Kick the
# downloader through the supervisor queue worker so it doesn't
# block the rest of the install. The operator can verify with
# `tail storage/logs/queue-worker.log`.
log "[9b/10] Seeding shared MW tree at $MW_SHARED_DIR (async)..."
install -d "$MW_SHARED_DIR"
if [[ ! -f "$MW_SHARED_DIR/artisan" ]]; then
    if php artisan microweber:download --queue=true 2>/dev/null; then
        log "  microweber:download dispatched to queue worker"
        MW_DOWNLOAD_PENDING=1
    else
        err "  microweber:download dispatch failed — run it manually after install"
        MW_DOWNLOAD_PENDING=2
    fi
else
    log "  shared tree already seeded — skipping download"
    MW_DOWNLOAD_PENDING=0
fi

# ---------------------------------------------------------------
# 10. Firewall
# ---------------------------------------------------------------
log "[10/10] Opening firewall port $MW_NGINX_PORT..."
if command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
    ufw allow "${MW_NGINX_PORT}/tcp" || true
elif command -v firewall-cmd >/dev/null 2>&1; then
    firewall-cmd --permanent --add-port="${MW_NGINX_PORT}/tcp" || true
    firewall-cmd --reload || true
fi

# ---------------------------------------------------------------
# Done
# ---------------------------------------------------------------
IP="$(hostname -I 2>/dev/null | awk '{print $1}' || echo 'SERVER_IP')"
cat <<EOF

==================================================================
  Microweber Virtualmin Plugin dashboard installation complete.
==================================================================

  Dashboard URL : https://${IP}:${MW_NGINX_PORT}
  Location      : ${MW_APP_DIR}
  Database      : ${MW_DB_NAME} (driver: ${MW_DB_DRIVER})
$( [[ "$MW_DB_DRIVER" == "mysql" ]] && echo "  DB User       : ${MW_DB_USER}" || echo "  SQLite path   : ${MW_DB_SQLITE_PATH}" )

  Webhook key — written to ${MW_APP_DIR}/.env (chmod 0600 root:root).
  The secret is intentionally NOT echoed here so a wrapping
  \`tee install.log\` or CI artifact capture can't leak it.

  When you're at a private terminal, retrieve and paste it into
  Webmin → "Microweber CMS Manager" → Module Config → Webhook key:

    sudo grep '^VIRTUALMIN_WEBHOOK_KEY=' ${MW_APP_DIR}/.env | cut -d= -f2-

  If you need to rotate the key (suspect leak, key rotation policy):

    sudo sed -i "s|^VIRTUALMIN_WEBHOOK_KEY=.*|VIRTUALMIN_WEBHOOK_KEY=\$(openssl rand -hex 32)|" ${MW_APP_DIR}/.env
    sudo -u root php ${MW_APP_DIR}/artisan config:cache
    sudo supervisorctl restart microweber:*

  Next steps:
    1. Create an admin account so https://<host>:${MW_NGINX_PORT}/admin/login lets you in:
         cd ${MW_APP_DIR}
         sudo -u root php artisan mw:make-admin                       # interactive
         # or non-interactive (Ansible / Terraform / GH Actions):
         sudo -u root php artisan mw:make-admin --email=you@local --password=...
         # Filament's bundled make:filament-user works too, but only
         # in TTY mode — mw:make-admin accepts flags and is idempotent.

    2. Install the Virtualmin Perl plugin (.wbm.gz):
         sudo /usr/share/webmin/install-module.pl \\
              \$(ls -1 ${SOURCE_DIR}/dist/virtualmin-microweber-*.wbm.gz | tail -1)
         # Then add 'virtualmin-microweber' to plugins= in
         # /etc/webmin/virtual-server/config and restart webmin.

    3. Verify services:
         systemctl status nginx
         systemctl status ${FPM_SERVICE}
         supervisorctl status microweber:*
         sudo ${SOURCE_DIR}/scripts/verify-dashboard-{nginx,php-fpm,supervisor,queue-worker,scheduler}.sh
$( case "$MW_DOWNLOAD_PENDING" in
     1) printf "    4. Wait for the shared MW tree download:\n         sudo tail -f ${MW_APP_DIR}/storage/logs/queue-worker.log\n         # Domain creation will fail until this completes." ;;
     2) printf "    4. Manually seed the shared MW tree (download failed in step 9b):\n         cd ${MW_APP_DIR} && sudo php artisan microweber:download --queue=false" ;;
     0) printf "    4. Shared MW tree already present — ready to create domains." ;;
   esac )

==================================================================
EOF

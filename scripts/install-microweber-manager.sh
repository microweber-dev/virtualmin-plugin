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
#   sudo ./install-microweber-manager.sh [--source=/path/to/repo]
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
for arg in "$@"; do
    case "$arg" in
        --source=*)
            SOURCE_DIR="${arg#*=}"
            ;;
        -h|--help)
            sed -n '1,25p' "$0"
            exit 0
            ;;
        *)
            echo "Unknown argument: $arg" >&2
            exit 1
            ;;
    esac
done

# ---------------------------------------------------------------
# Logging helpers
# ---------------------------------------------------------------
log() { printf '\033[1;34m[%s]\033[0m %s\n' "$(date +%H:%M:%S)" "$*"; }
err() { printf '\033[1;31m[ERROR]\033[0m %s\n' "$*" >&2; }
die() { err "$*"; exit 1; }

# ---------------------------------------------------------------
# Guards
# ---------------------------------------------------------------
[[ $EUID -eq 0 ]] || die "This script must be run as root (use sudo)."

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
# 8. Dedicated MySQL database
# ---------------------------------------------------------------
log "[8/10] Creating MySQL database and user..."
if command -v mysql >/dev/null 2>&1; then
    # Only generate/store password once — reuse if already configured in .env
    if [[ -f "$MW_APP_DIR/.env" ]] && grep -q '^DB_PASSWORD=' "$MW_APP_DIR/.env"; then
        MW_DB_PASS=$(grep '^DB_PASSWORD=' "$MW_APP_DIR/.env" | cut -d= -f2-)
        log "  Reusing existing DB password from .env"
    else
        MW_DB_PASS="$(openssl rand -base64 24 | tr -d '/+=' | head -c 32)"
    fi

    mysql -e "CREATE DATABASE IF NOT EXISTS \`${MW_DB_NAME}\`;"
    mysql -e "CREATE USER IF NOT EXISTS '${MW_DB_USER}'@'127.0.0.1' IDENTIFIED BY '${MW_DB_PASS}';"
    mysql -e "ALTER USER '${MW_DB_USER}'@'127.0.0.1' IDENTIFIED BY '${MW_DB_PASS}';"
    mysql -e "GRANT ALL PRIVILEGES ON \`${MW_DB_NAME}\`.* TO '${MW_DB_USER}'@'127.0.0.1';"
    mysql -e "FLUSH PRIVILEGES;"
else
    err "mysql CLI not found — install Virtualmin with MySQL first."
    MW_DB_PASS=""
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

# Composer
if [[ -f composer.json ]]; then
    composer install --no-dev --optimize-autoloader --no-interaction
fi

# .env
if [[ ! -f .env ]]; then
    if [[ -f .env.example ]]; then
        cp .env.example .env
    else
        : > .env
    fi
fi

# Patch DB credentials
if [[ -n "$MW_DB_PASS" ]]; then
    sed -i "s/^DB_CONNECTION=.*/DB_CONNECTION=mysql/" .env 2>/dev/null || echo "DB_CONNECTION=mysql" >> .env
    sed -i "s/^DB_HOST=.*/DB_HOST=127.0.0.1/" .env 2>/dev/null || echo "DB_HOST=127.0.0.1" >> .env
    sed -i "s/^DB_PORT=.*/DB_PORT=3306/" .env 2>/dev/null || echo "DB_PORT=3306" >> .env
    sed -i "s/^DB_DATABASE=.*/DB_DATABASE=${MW_DB_NAME}/" .env 2>/dev/null || echo "DB_DATABASE=${MW_DB_NAME}" >> .env
    sed -i "s/^DB_USERNAME=.*/DB_USERNAME=${MW_DB_USER}/" .env 2>/dev/null || echo "DB_USERNAME=${MW_DB_USER}" >> .env
    sed -i "s|^DB_PASSWORD=.*|DB_PASSWORD=${MW_DB_PASS}|" .env 2>/dev/null || echo "DB_PASSWORD=${MW_DB_PASS}" >> .env
fi

# Generate app key if missing
if ! grep -qE '^APP_KEY=base64:' .env; then
    php artisan key:generate --force
fi

# Storage symlink + cache dirs
install -d -m 0775 storage/app storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

# Migrations
php artisan migrate --force || err "Migrations failed — will need manual intervention"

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

# Start supervisor processes
supervisorctl reread
supervisorctl update
supervisorctl start microweber:* 2>/dev/null || true

systemctl restart "$FPM_SERVICE"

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
  Database      : ${MW_DB_NAME}
  DB User       : ${MW_DB_USER}

  Next steps:
    1. Create an admin account:
         cd ${MW_APP_DIR}
         sudo php artisan make:filament-user

    2. Verify services:
         systemctl status nginx
         systemctl status ${FPM_SERVICE}
         supervisorctl status microweber:*

    3. Install the Virtualmin Perl plugin (see plugin/ directory).

==================================================================
EOF

#!/usr/bin/env bash
# uninstall-microweber-manager.sh
# Removes the Microweber Virtualmin Plugin dashboard installation.
#
# Stops Supervisor processes, removes Supervisor/Nginx/PHP-FPM configs,
# then deletes the Laravel app directory. The dedicated MySQL database is
# preserved by default — pass --drop-database to remove it.
#
# Usage:
#   sudo ./uninstall-microweber-manager.sh [--drop-database] [--keep-app-dir]
#
# Environment overrides: same as install-microweber-manager.sh.

set -euo pipefail

readonly MW_APP_DIR="${MW_APP_DIR:-/usr/share/microweber/virtualmin-plugin}"
readonly MW_PHP_VERSION="${MW_PHP_VERSION:-8.3}"
readonly MW_DB_NAME="${MW_DB_NAME:-microweber_manager}"
readonly MW_DB_USER="${MW_DB_USER:-microweber_plugin}"
readonly MW_NGINX_SSL_DIR="/etc/nginx/ssl/microweber-virtualmin-plugin"
readonly MW_NGINX_PORT="8443"

DROP_DB=0
KEEP_APP_DIR=0
for arg in "$@"; do
    case "$arg" in
        --drop-database) DROP_DB=1 ;;
        --keep-app-dir)  KEEP_APP_DIR=1 ;;
        -h|--help) sed -n '1,18p' "$0"; exit 0 ;;
        *) echo "Unknown argument: $arg" >&2; exit 1 ;;
    esac
done

log() { printf '\033[1;34m[%s]\033[0m %s\n' "$(date +%H:%M:%S)" "$*"; }
die() { printf '\033[1;31m[ERROR]\033[0m %s\n' "$*" >&2; exit 1; }

[[ $EUID -eq 0 ]] || die "Must run as root."

# Detect OS for paths
if [[ -f /etc/os-release ]]; then
    # shellcheck disable=SC1091
    . /etc/os-release
    case "${ID:-}${ID_LIKE:-}" in
        *debian*|*ubuntu*)
            FPM_POOL_DIR="/etc/php/${MW_PHP_VERSION}/fpm/pool.d"
            FPM_SERVICE="php${MW_PHP_VERSION}-fpm"
            NGINX_SITES_AVAILABLE="/etc/nginx/sites-available/microweber-dashboard.conf"
            NGINX_SITES_ENABLED="/etc/nginx/sites-enabled/microweber-dashboard"
            ;;
        *)
            FPM_POOL_DIR="/etc/php-fpm.d"
            FPM_SERVICE="php-fpm"
            NGINX_SITES_AVAILABLE="/etc/nginx/conf.d/microweber-dashboard.conf"
            NGINX_SITES_ENABLED=""
            ;;
    esac
fi

log "[1/6] Stopping Supervisor processes..."
if command -v supervisorctl >/dev/null 2>&1; then
    supervisorctl stop microweber:* 2>/dev/null || true
    supervisorctl remove mw-queue-worker 2>/dev/null || true
    supervisorctl remove mw-scheduler 2>/dev/null || true
fi

log "[2/6] Removing Supervisor config..."
rm -f /etc/supervisor/conf.d/microweber-dashboard.conf
supervisorctl reread 2>/dev/null || true
supervisorctl update 2>/dev/null || true

log "[3/6] Removing Nginx site..."
rm -f "$NGINX_SITES_AVAILABLE"
[[ -n "${NGINX_SITES_ENABLED:-}" ]] && rm -f "$NGINX_SITES_ENABLED"
if command -v nginx >/dev/null 2>&1; then
    nginx -t && systemctl reload nginx || true
fi

log "[4/6] Removing PHP-FPM pool..."
rm -f "$FPM_POOL_DIR/microweber-dashboard.conf"
rm -f "/etc/systemd/system/${FPM_SERVICE}.service.d/microweber-allow-root.conf"
rmdir "/etc/systemd/system/${FPM_SERVICE}.service.d" 2>/dev/null || true
systemctl daemon-reload 2>/dev/null || true
systemctl restart "$FPM_SERVICE" 2>/dev/null || true

log "[5/6] Closing firewall port..."
if command -v ufw >/dev/null 2>&1 && ufw status | grep -q "Status: active"; then
    ufw delete allow "${MW_NGINX_PORT}/tcp" 2>/dev/null || true
elif command -v firewall-cmd >/dev/null 2>&1; then
    firewall-cmd --permanent --remove-port="${MW_NGINX_PORT}/tcp" 2>/dev/null || true
    firewall-cmd --reload 2>/dev/null || true
fi

log "[6/6] Cleaning up files and database..."

if [[ $DROP_DB -eq 1 ]]; then
    if command -v mysql >/dev/null 2>&1; then
        mysql -e "DROP DATABASE IF EXISTS \`${MW_DB_NAME}\`;"
        mysql -e "DROP USER IF EXISTS '${MW_DB_USER}'@'127.0.0.1';"
        mysql -e "FLUSH PRIVILEGES;"
        log "  Database dropped: ${MW_DB_NAME}"
    fi
else
    log "  Preserving database ${MW_DB_NAME} (pass --drop-database to remove)"
fi

if [[ $KEEP_APP_DIR -eq 0 ]]; then
    # Safety: require that the target really is the expected path.
    case "$MW_APP_DIR" in
        /usr/share/microweber/*)
            rm -rf "$MW_APP_DIR"
            log "  Removed $MW_APP_DIR"
            ;;
        *)
            die "Refusing to remove app dir outside /usr/share/microweber: $MW_APP_DIR"
            ;;
    esac
    rm -rf "$MW_NGINX_SSL_DIR"
else
    log "  Keeping app directory: $MW_APP_DIR"
fi

log "Uninstall complete."

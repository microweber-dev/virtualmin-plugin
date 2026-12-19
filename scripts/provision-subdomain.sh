#!/usr/bin/env bash
#
# provision-subdomain.sh — create one Microweber subdomain end-to-end.
#
# Creates a Virtualmin SUB-SERVER <label>.<parent> under an existing
# parent virtual server (so it shares the parent's unix user) and
# installs Microweber from the shared tree with a chosen template, then
# flips it to a CGI-family PHP mode. This is a thin operator convenience
# over the plugin's own plugin/scripts/install-microweber.sh — handy for
# spinning up demo/test sites or bulk-provisioning without driving the
# Webmin UI.
#
# Sub-servers share the parent unix user, so they also share that
# user's disk quota. For a separate account (own unix user, unlimited
# quota, no DNS/mail), use scripts/provision-account.sh instead.
#
# Usage:
#   scripts/provision-subdomain.sh <label> <parent-domain> [template] [db_driver]
#
#   label         subdomain label, e.g. "test1"  -> test1.<parent>
#   parent-domain existing Virtualmin server, e.g. mwdev.example.com
#   template      Microweber template slug (default: default = Bootstrap)
#   db_driver     sqlite|mysql (default: sqlite)
#
# Environment overrides:
#   MW_SHARED_APP  shared Microweber tree  (default /usr/share/microweber/latest)
#   MW_PHP_BIN     PHP CLI binary          (default: autodetected php8.4/php)
#   MW_PHP_MODE    PHP exec mode(s) to try (default "fcgid cgi"; first that
#                  modify-web accepts wins — mirrors the plugin's php_mode)
#   VIRTUALMIN_BIN virtualmin CLI          (default /usr/sbin/virtualmin)
#
# Run as root (or a sudoer): it shells out to virtualmin + the installer.
set -uo pipefail

LABEL="${1:?usage: provision-subdomain.sh <label> <parent-domain> [template] [db_driver]}"
PARENT="${2:?usage: provision-subdomain.sh <label> <parent-domain> [template] [db_driver]}"
TEMPLATE="${3:-default}"
DB_DRIVER="${4:-sqlite}"

DOMAIN="${LABEL}.${PARENT}"
SHARED="${MW_SHARED_APP:-/usr/share/microweber/latest}"
VMIN="${VIRTUALMIN_BIN:-/usr/sbin/virtualmin}"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INSTALLER="${SCRIPT_DIR}/../plugin/scripts/install-microweber.sh"

# sudo only when not already root.
SUDO=""
[ "$(id -u)" -eq 0 ] || SUDO="sudo"

# Autodetect a PHP CLI binary if not provided.
PHP_BIN="${MW_PHP_BIN:-}"
if [ -z "$PHP_BIN" ]; then
    for c in php8.4 php8.3 php8.2 php; do
        if command -v "$c" >/dev/null 2>&1; then PHP_BIN="$(command -v "$c")"; break; fi
    done
fi
[ -n "$PHP_BIN" ] || { echo "no PHP CLI found (set MW_PHP_BIN)"; exit 1; }

echo "=== provisioning ${DOMAIN} (template=${TEMPLATE}, db=${DB_DRIVER}) ==="

# 1. Create the sub-server if it doesn't already exist.
if $SUDO "$VMIN" list-domains --name-only 2>/dev/null | grep -qx "$DOMAIN"; then
    echo "[$DOMAIN] already exists — skipping create-domain"
else
    echo "[$DOMAIN] creating sub-server under $PARENT ..."
    $SUDO "$VMIN" create-domain --domain "$DOMAIN" --parent "$PARENT" --web --dir \
        >/dev/null 2>&1 || { echo "[$DOMAIN] create-domain FAILED"; exit 1; }
fi

HOME_DIR="$($SUDO "$VMIN" list-domains --domain "$DOMAIN" --home-only 2>/dev/null)"
[ -n "$HOME_DIR" ] || { echo "[$DOMAIN] could not resolve home dir"; exit 1; }
USER_NAME="$($SUDO "$VMIN" list-domains --domain "$DOMAIN" --user-only 2>/dev/null)"
[ -n "$USER_NAME" ] || { echo "[$DOMAIN] could not resolve unix user"; exit 1; }

# 2. Install Microweber from the shared tree with the template.
$SUDO bash "$INSTALLER" \
    "$HOME_DIR/microweber" "$SHARED" "$HOME_DIR/public_html" \
    "$USER_NAME" "$USER_NAME" "$PHP_BIN" "$DOMAIN" \
    "symlink" "$DB_DRIVER" "en" "$TEMPLATE" 2>&1 | tail -3

# 3. Flip PHP exec mode to a CGI-family mode (first that is accepted).
for m in ${MW_PHP_MODE:-fcgid cgi}; do
    if $SUDO "$VMIN" modify-web --domain "$DOMAIN" --mode "$m" >/dev/null 2>&1; then
        echo "[$DOMAIN] php mode → $m"; break
    fi
done

# 4. Report verification facts.
I="$HOME_DIR/microweber"
TPL="$($SUDO -u "$USER_NAME" sqlite3 "$I/storage/database.sqlite" \
    "SELECT option_value FROM options WHERE option_key='current_template' LIMIT 1;" 2>/dev/null)"
CODE="$(curl -sk -o /dev/null -w '%{http_code}' --max-time 25 "https://$DOMAIN/" 2>/dev/null)"
echo "[$DOMAIN] installed_template=${TPL:-?}  http=${CODE:-?}"

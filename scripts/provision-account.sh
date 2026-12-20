#!/usr/bin/env bash
#
# provision-account.sh — create one top-level Microweber ACCOUNT.
#
# Unlike scripts/provision-subdomain.sh (create-domain --parent, which
# shares the parent unix user and therefore the parent's disk quota),
# this creates a separate Virtualmin account:
#
#   * own unix user (--unix)
#   * own home directory (--dir) and website (--web)
#   * Webmin login (--webmin)
#   * UNLIMITED disk and user quotas
#   * no DNS and no mail (a wildcard record covers the name)
#
# There is no --parent. The <parent-domain> argument is only the DNS
# suffix used to build <label>.<parent-domain>. It is not a Virtualmin
# parent server.
#
# Usage:
#   scripts/provision-account.sh <label> <parent-domain> [template] [db_driver]
#
#   label          account label, e.g. "dream" -> dream.<parent-domain>
#   parent-domain  DNS suffix only, e.g. sites.example.com
#   template       Microweber template slug (default: default = Bootstrap)
#   db_driver      sqlite|mysql (default: sqlite)
#
# Environment overrides (same as provision-subdomain.sh):
#   MW_SHARED_APP  shared Microweber tree  (default /usr/share/microweber/latest)
#   MW_PHP_BIN     PHP CLI binary          (default: autodetected php8.4/php)
#   MW_PHP_MODE    PHP exec mode(s) to try (default "fcgid cgi")
#   VIRTUALMIN_BIN virtualmin CLI          (default /usr/sbin/virtualmin)
#   MW_QUOTA       disk quota              (default UNLIMITED)
#   MW_UQUOTA      user quota              (default UNLIMITED)
#
# Does not delete an existing domain. Run as root (or a sudoer).
set -uo pipefail

LABEL="${1:?usage: provision-account.sh <label> <parent-domain> [template] [db_driver]}"
PARENT="${2:?usage: provision-account.sh <label> <parent-domain> [template] [db_driver]}"
TEMPLATE="${3:-default}"
DB_DRIVER="${4:-sqlite}"

DOMAIN="${LABEL}.${PARENT}"
SHARED="${MW_SHARED_APP:-/usr/share/microweber/latest}"
VMIN="${VIRTUALMIN_BIN:-/usr/sbin/virtualmin}"
QUOTA="${MW_QUOTA:-UNLIMITED}"
UQUOTA="${MW_UQUOTA:-UNLIMITED}"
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

echo "=== provisioning account ${DOMAIN} (template=${TEMPLATE}, db=${DB_DRIVER}) ==="

# 1. Create the top-level account if it doesn't already exist.
#    No --parent, no --dns, no --mail. Own unix user, unlimited quota.
if $SUDO "$VMIN" list-domains --name-only 2>/dev/null | grep -qx "$DOMAIN"; then
    echo "[$DOMAIN] already exists — skipping create-domain"
else
    echo "[$DOMAIN] creating top-level account ..."
    command -v openssl >/dev/null 2>&1 || { echo "openssl is required to generate the account password"; exit 1; }
    PASS="$(openssl rand -base64 12)"
    $SUDO "$VMIN" create-domain \
        --domain "$DOMAIN" \
        --pass "$PASS" \
        --unix --dir --web --webmin \
        --quota "$QUOTA" \
        --uquota "$UQUOTA" \
        >/dev/null 2>&1 || { echo "[$DOMAIN] create-domain FAILED"; exit 1; }
fi

HOME_DIR="$($SUDO "$VMIN" list-domains --domain "$DOMAIN" --home-only 2>/dev/null | tr -d '[:space:]')"
[ -n "$HOME_DIR" ] || { echo "[$DOMAIN] could not resolve home dir"; exit 1; }
USER_NAME="$($SUDO "$VMIN" list-domains --domain "$DOMAIN" --user-only 2>/dev/null | tr -d '[:space:]')"
[ -n "$USER_NAME" ] || { echo "[$DOMAIN] could not resolve unix user"; exit 1; }

# 2. Install Microweber from the shared tree. The installer symlinks
#    public/templates at the shared tree and switches the vhost to
#    +FollowSymLinks when that shared directory exists.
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

# 4. Re-apply FollowSymLinks after modify-web. Template assets in the
#    shared tree are root-owned, so +SymLinksIfOwnerMatch 403s them.
#    The installer does this too; repeating it is harmless and keeps
#    the vhost correct if modify-web rewrote Options.
if [ -d /etc/apache2/sites-available ]; then
    prev_nullglob=$(shopt -p nullglob || true)
    shopt -s nullglob
    for vh in /etc/apache2/sites-available/*"${DOMAIN}"*; do
        if grep -q '+SymLinksIfOwnerMatch' "$vh"; then
            $SUDO sed -i 's/+SymLinksIfOwnerMatch/+FollowSymLinks/g' "$vh"
            echo "[$DOMAIN] vhost $vh → +FollowSymLinks"
        fi
    done
    eval "$prev_nullglob"
fi

# 5. Report verification facts. DNS is not created by this script, so
#    the HTTP probe is best-effort.
I="$HOME_DIR/microweber"
TPL="$($SUDO -u "$USER_NAME" sqlite3 "$I/storage/database.sqlite" \
    "SELECT option_value FROM options WHERE option_key='current_template' LIMIT 1;" 2>/dev/null)"
CODE="$(curl -sk -o /dev/null -w '%{http_code}' --max-time 25 "https://$DOMAIN/" 2>/dev/null || true)"
echo "[$DOMAIN] user=$USER_NAME home=$HOME_DIR installed_template=${TPL:-?}  http=${CODE:-?}"

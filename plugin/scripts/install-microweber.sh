#!/usr/bin/env bash
# install-microweber.sh
# Installs Microweber on a Virtualmin virtual server.
#
# Invoked by virtual_feature.pl::feature_setup when a domain is created
# with the Microweber feature enabled. Runs as root so it can chown the
# install to the domain's unix user after extracting it.
#
# Usage:
#   install-microweber.sh <install_path> <shared_path> <public_html> \
#                         <user> <group> <php_bin> <domain> \
#                         [install_type] [db_driver]
#
# Positional arguments:
#   install_path : /home/<user>/microweber
#   shared_path  : /usr/share/microweber/latest  (shared source tree)
#   public_html  : /home/<user>/public_html
#   user         : unix user that owns the domain
#   group        : unix group that owns the domain
#   php_bin      : PHP CLI binary to run (e.g. /usr/bin/php8.3)
#   domain       : fully qualified domain name (e.g. example.com)
#   install_type : "symlink" (default) or "standalone"
#   db_driver    : "sqlite" (default) or "mysql"

set -euo pipefail

# ---------------------------------------------------------------
# Argument parsing
# ---------------------------------------------------------------
if [[ $# -lt 7 ]]; then
    echo "Usage: $0 <install_path> <shared_path> <public_html> <user> <group> <php_bin> <domain> [install_type] [db_driver]" >&2
    exit 2
fi

readonly INSTALL_PATH="$1"
readonly SHARED_PATH="$2"
readonly PUBLIC_HTML="$3"
readonly DOMAIN_USER="$4"
readonly DOMAIN_GROUP="$5"
readonly PHP_BIN="$6"
readonly DOMAIN="$7"
readonly INSTALL_TYPE="${8:-symlink}"
readonly DB_DRIVER="${9:-sqlite}"

log() { printf '[install-microweber] %s\n' "$*"; }
die() { printf '[install-microweber][ERROR] %s\n' "$*" >&2; exit 1; }

[[ -d "$SHARED_PATH" ]] || die "Shared Microweber path not found: $SHARED_PATH"
[[ -f "$SHARED_PATH/artisan" ]] || die "Shared tree is missing artisan: $SHARED_PATH/artisan"
command -v "$PHP_BIN" >/dev/null 2>&1 || die "PHP binary not found: $PHP_BIN"
id "$DOMAIN_USER" >/dev/null 2>&1 || die "Unix user does not exist: $DOMAIN_USER"

# ---------------------------------------------------------------
# 1. Install directory
# ---------------------------------------------------------------
log "Preparing $INSTALL_PATH"
mkdir -p "$INSTALL_PATH"
chown "$DOMAIN_USER:$DOMAIN_GROUP" "$INSTALL_PATH"

# ---------------------------------------------------------------
# 2. Run the Microweber installer (shared-server-scripts package)
# ---------------------------------------------------------------
# The shared tree ships an artisan command from the shared-server-scripts
# package that handles symlink/standalone installs plus DB provisioning.
# We run it as the domain user so newly created files start owned correctly.
log "Running microweber:install for $DOMAIN (type=$INSTALL_TYPE, db=$DB_DRIVER)"

sudo -u "$DOMAIN_USER" -H "$PHP_BIN" "$SHARED_PATH/artisan" microweber:install \
    --path="$INSTALL_PATH" \
    --source="$SHARED_PATH" \
    --url="$DOMAIN" \
    --type="$INSTALL_TYPE" \
    --db-driver="$DB_DRIVER" \
    --non-interactive 2>&1 | sed 's/^/[mw:install] /'

# ---------------------------------------------------------------
# 3. Swap public_html → microweber/public symlink
# ---------------------------------------------------------------
# Only touch public_html if it isn't already pointing where we want.
if [[ -L "$PUBLIC_HTML" ]]; then
    current_target="$(readlink -f "$PUBLIC_HTML" || true)"
    if [[ "$current_target" == "$INSTALL_PATH/public" ]]; then
        log "public_html already symlinked to $INSTALL_PATH/public — skipping swap"
    else
        log "Replacing existing symlink $PUBLIC_HTML → $current_target"
        rm -f "$PUBLIC_HTML"
        ln -s "$INSTALL_PATH/public" "$PUBLIC_HTML"
    fi
elif [[ -d "$PUBLIC_HTML" ]]; then
    # Real directory — back it up so we can restore on uninstall.
    local_backup="${PUBLIC_HTML}_old"
    if [[ -e "$local_backup" ]]; then
        log "Backup directory $local_backup already exists — leaving it untouched"
    else
        log "Backing up existing $PUBLIC_HTML → $local_backup"
        mv "$PUBLIC_HTML" "$local_backup"
    fi
    ln -s "$INSTALL_PATH/public" "$PUBLIC_HTML"

    # Preserve cgi-bin that Virtualmin provisioned in the original tree.
    if [[ -d "${local_backup}/cgi-bin" && ! -e "$INSTALL_PATH/public/cgi-bin" ]]; then
        cp -a "${local_backup}/cgi-bin" "$INSTALL_PATH/public/cgi-bin"
    fi
else
    log "No public_html at $PUBLIC_HTML — creating fresh symlink"
    mkdir -p "$(dirname "$PUBLIC_HTML")"
    ln -s "$INSTALL_PATH/public" "$PUBLIC_HTML"
fi

# ---------------------------------------------------------------
# 4. Final permissions
# ---------------------------------------------------------------
log "Setting permissions on $INSTALL_PATH"
chown -R "$DOMAIN_USER:$DOMAIN_GROUP" "$INSTALL_PATH"

# Microweber needs storage and public/storage writable by the PHP process.
if [[ -d "$INSTALL_PATH/storage" ]]; then
    chmod -R u+rwX,g+rX "$INSTALL_PATH/storage"
fi
if [[ -d "$INSTALL_PATH/public/storage" ]]; then
    chmod -R u+rwX,g+rX "$INSTALL_PATH/public/storage"
fi

# Also reset ownership on the symlink so Apache/Nginx sees the right user.
chown -h "$DOMAIN_USER:$DOMAIN_GROUP" "$PUBLIC_HTML"

log "Microweber installed successfully for $DOMAIN"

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
    echo "Usage: $0 <install_path> <shared_path> <public_html> <user> <group> <php_bin> <domain> [install_type] [db_driver] [language] [template]" >&2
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
readonly LANGUAGE="${10:-en}"
readonly TEMPLATE="${11:-default}"

log() { printf '[install-microweber] %s\n' "$*"; }
die() { printf '[install-microweber][ERROR] %s\n' "$*" >&2; exit 1; }

[[ -d "$SHARED_PATH" ]] || die "Shared Microweber path not found: $SHARED_PATH"
[[ -f "$SHARED_PATH/artisan" ]] || die "Shared tree is missing artisan: $SHARED_PATH/artisan"
command -v "$PHP_BIN" >/dev/null 2>&1 || die "PHP binary not found: $PHP_BIN"
id "$DOMAIN_USER" >/dev/null 2>&1 || die "Unix user does not exist: $DOMAIN_USER"

# ---------------------------------------------------------------
# 1. Install directory — symlink or copy from the shared tree
# ---------------------------------------------------------------
# Lay out the per-domain install tree. symlink = every file from
# SHARED_PATH is symlinked into INSTALL_PATH; standalone = full
# copy. Either way the domain's storage/ + bootstrap/cache/ must
# be real writable dirs (not symlinks) so MW can write logs,
# sessions and compiled views without touching the shared tree.
log "Preparing $INSTALL_PATH (install_type=$INSTALL_TYPE)"
mkdir -p "$INSTALL_PATH"
chown "$DOMAIN_USER:$DOMAIN_GROUP" "$INSTALL_PATH"

if [[ "$INSTALL_TYPE" == "standalone" ]]; then
    # Full copy — slower on first create but the install is
    # self-contained and survives a shared-tree upgrade.
    log "Copying $SHARED_PATH → $INSTALL_PATH"
    cp -a "$SHARED_PATH/." "$INSTALL_PATH/"
else
    # Symlink every top-level entry EXCEPT the dirs that need
    # per-domain handling below (see long comment in section
    # "Why public/index.php and bootstrap/app.php are NOT symlinks").
    for entry in "$SHARED_PATH"/* "$SHARED_PATH"/.[!.]*; do
        [[ -e "$entry" ]] || continue
        base=$(basename "$entry")
        case "$base" in
            storage|bootstrap|userfiles|public|config|artisan|.env|.env.*)
                continue ;;
        esac
        if [[ ! -e "$INSTALL_PATH/$base" ]]; then
            ln -s "$entry" "$INSTALL_PATH/$base"
        fi
    done

    # Why artisan is NOT a symlink (same __DIR__ trap as bootstrap/app.php
    # and public/index.php): PHP resolves __DIR__/__FILE__ through symlinks
    # to the link's REAL target. artisan does `require __DIR__.'/bootstrap/
    # app.php'`, so a symlinked artisan loads the SHARED tree's bootstrap
    # and base_path() becomes the shared tree — every `php artisan …` for
    # this domain (key:generate, microweber:install, cache:clear) would then
    # operate on the shared install instead of the per-domain one (install
    # against the wrong DB, and key:generate rewriting the shared .env).
    # Keep artisan as a real per-domain file so the CLI entrypoint chains
    # back to the per-domain root exactly like the web entrypoint does.
    cp -f "$SHARED_PATH/artisan" "$INSTALL_PATH/artisan"

    # Why public/index.php and bootstrap/app.php are NOT symlinks:
    # Laravel derives base_path() from `realpath(__DIR__.'/../')`
    # inside bootstrap/app.php. PHP's __DIR__ resolves the script's
    # real filesystem location, so if bootstrap/app.php is a symlink
    # into the shared tree, __DIR__ = /usr/share/microweber/latest/
    # bootstrap, and base_path() points at the SHARED tree — which
    # means userfiles_path(), media_base_path(), storage_path() all
    # ignore the per-domain dirs we just created and target the
    # shared tree instead. Fix: keep public/index.php and
    # bootstrap/app.php as real per-domain files so __DIR__ chains
    # back to the per-domain install root; the heavy stuff
    # (vendor/, public/build/, everything in bootstrap/ other than
    # app.php) stays symlinked for space efficiency.
    mkdir -p "$INSTALL_PATH/bootstrap"
    for entry in "$SHARED_PATH"/bootstrap/*; do
        [[ -e "$entry" ]] || continue
        base=$(basename "$entry")
        case "$base" in
            app.php|cache) continue ;;
        esac
        if [[ ! -e "$INSTALL_PATH/bootstrap/$base" ]]; then
            ln -s "$entry" "$INSTALL_PATH/bootstrap/$base"
        fi
    done
    mkdir -p "$INSTALL_PATH/bootstrap/cache"
    cp -f "$SHARED_PATH/bootstrap/app.php" "$INSTALL_PATH/bootstrap/app.php"

    # config/ — real per-domain dir (full copy, ~190KB total).
    # Microweber's install controller writes config/app.php during
    # setup (APP_KEY, site URL, locale), and various modules may
    # rewrite per-site config at runtime. A symlink into the shared
    # tree makes those writes target root-owned files and fail with
    # "Permission denied". Config is small + always divergent per
    # site, so full-copy is the natural shape.
    if [[ ! -d "$INSTALL_PATH/config" ]]; then
        cp -a "$SHARED_PATH/config" "$INSTALL_PATH/config"
    fi

    # public/ — FULL per-domain copy (~13MB, mostly Vite build/).
    # We can't symlink entries into the shared tree here because
    # Virtualmin's Apache vhost uses `Options +SymLinksIfOwnerMatch`,
    # which blocks a domain-user-owned symlink that points at a
    # root-owned shared file. That manifests as 403 on favicon,
    # /build/manifest.json, and every /build/assets/*.js — which
    # breaks the Filament admin panel and the LiveEdit overlay
    # (admin-app-*.js, live-edit-app-*.js, etc.). Copying the whole
    # tree makes every file domain-owned, so Apache serves them
    # directly without needing SymLinks permission.
    if [[ ! -d "$INSTALL_PATH/public" ]]; then
        cp -a "$SHARED_PATH/public" "$INSTALL_PATH/public"
    fi

    # userfiles/ — shared code (templates, modules, elements, fonts)
    # is symlinked in, but userfiles/media MUST be a real per-domain
    # writable directory. Microweber's setup-wizard server check fails
    # if media is a symlink because user-uploaded content has to live
    # inside the domain's own tree (separate backups, disk quotas,
    # per-tenant media isolation).
    mkdir -p "$INSTALL_PATH/userfiles"
    for entry in "$SHARED_PATH"/userfiles/* "$SHARED_PATH"/userfiles/.[!.]*; do
        [[ -e "$entry" ]] || continue
        base=$(basename "$entry")
        [[ "$base" == "media" ]] && continue
        if [[ ! -e "$INSTALL_PATH/userfiles/$base" ]]; then
            ln -s "$entry" "$INSTALL_PATH/userfiles/$base"
        fi
    done
    mkdir -p "$INSTALL_PATH/userfiles/media"
fi

# storage/ is always per-domain (logs, sessions, compiled views,
# and the SQLite DB file when db_driver=sqlite all live here).
mkdir -p "$INSTALL_PATH/storage/app"           \
         "$INSTALL_PATH/storage/framework/cache" \
         "$INSTALL_PATH/storage/framework/sessions" \
         "$INSTALL_PATH/storage/framework/views" \
         "$INSTALL_PATH/storage/logs"

# ---------------------------------------------------------------
# 2. .env with sane per-domain defaults + Microweber install
# ---------------------------------------------------------------
# Write a per-domain .env so artisan doesn't fall back to the
# shared tree's .env (which may not exist). Keep the file minimal
# — APP_KEY is generated by artisan below, DB config is picked up
# by microweber:install from the --db-* flags we pass.
log "Writing $INSTALL_PATH/.env"
cat > "$INSTALL_PATH/.env" <<ENV
APP_ENV=production
APP_DEBUG=false
APP_URL=https://${DOMAIN}
DB_CONNECTION=${DB_DRIVER}
DB_DATABASE=${INSTALL_PATH}/storage/database.sqlite
LOG_CHANNEL=single
LOG_PATH=${INSTALL_PATH}/storage/logs/laravel.log
ENV
if [[ "$DB_DRIVER" == "sqlite" ]]; then
    : > "$INSTALL_PATH/storage/database.sqlite"
fi

# Ownership BEFORE artisan so the domain user can actually write.
chown -R "$DOMAIN_USER:$DOMAIN_GROUP" "$INSTALL_PATH"

log "Generating Laravel APP_KEY"
sudo -u "$DOMAIN_USER" -H "$PHP_BIN" "$INSTALL_PATH/artisan" key:generate --force \
    2>&1 | sed 's/^/[mw:key] /' || log "key:generate failed (non-fatal, MW installer will regenerate)"

log "Running microweber:install for $DOMAIN (db=$DB_DRIVER lang=$LANGUAGE template=$TEMPLATE)"
# microweber:install's real signature: --db-driver --db-name
# --db-username --db-password --email --username --password
# --language --template --default-content. No --path / --source /
# --url flags; it runs against the current install's artisan.
#
# --template=default is the safe blank default; passing the caller's
# value only when it isn't literally "default" avoids calling MW with
# a flag whose stock value is already the command's own default (MW
# log-warns on unknown template slugs).
MW_INSTALL_ARGS=(
    --db-driver="$DB_DRIVER"
    --db-name="$INSTALL_PATH/storage/database.sqlite"
    --email="admin@${DOMAIN}"
    --username="admin"
    --password="$(head -c 12 /dev/urandom | base64 | tr -d '+/=' | head -c 16)"
    --language="$LANGUAGE"
    --no-interaction
)
if [[ -n "$TEMPLATE" && "$TEMPLATE" != "default" ]]; then
    MW_INSTALL_ARGS+=(--template="$TEMPLATE")
fi

sudo -u "$DOMAIN_USER" -H \
    APP_URL="https://${DOMAIN}" \
    "$PHP_BIN" "$INSTALL_PATH/artisan" microweber:install \
    "${MW_INSTALL_ARGS[@]}" 2>&1 | sed 's/^/[mw:install] /' \
    || log "microweber:install reported non-zero — files are laid out, operator can finish via https://${DOMAIN}/"

# Publish the active template's assets (resources/assets -> public/templates/
# <slug>) so a self-contained template ships its OWN layout/demo images rather
# than borrowing another template's (template_asset() falls back to Big only
# when a template hasn't published its copy). public/ is a per-domain copy so
# this writes into this install only. Best-effort; safe to re-run.
if [[ -n "$TEMPLATE" && "$TEMPLATE" != "default" ]]; then
    log "Publishing template assets for $TEMPLATE"
    sudo -u "$DOMAIN_USER" -H "$PHP_BIN" "$INSTALL_PATH/artisan" template:publish "$TEMPLATE" 2>&1 \
        | sed 's/^/[mw:publish] /' || log "template:publish $TEMPLATE reported non-zero (non-fatal)"
fi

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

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
    echo "Usage: $0 <install_path> <shared_path> <public_html> <user> <group> <php_bin> <domain> [install_type] [db_driver] [language] [template] [default_content]" >&2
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
# Install the template's default content (starter pages + their images) so a
# freshly provisioned site is not blank. Defaults ON; pass "0" to leave the
# site empty for operators who import their own content afterwards.
readonly WITH_DEFAULT_CONTENT="${12:-1}"

# Set when symlink-mode replaces public/templates with the shared tree.
USE_SHARED_TEMPLATES=0

log() { printf '[install-microweber] %s\n' "$*"; }
die() { printf '[install-microweber][ERROR] %s\n' "$*" >&2; exit 1; }

# True when the shared tree already has published files for this template.
# template:publish writes resources/assets to public/templates/<lower-slug>/.
shared_template_asset_ready() {
    local slug="$1"
    local lower candidate contents
    lower=$(printf '%s' "$slug" | tr '[:upper:]' '[:lower:]')
    for candidate in \
        "$SHARED_PATH/public/templates/$slug" \
        "$SHARED_PATH/public/templates/$lower"
    do
        [[ -d "$candidate" ]] || continue
        contents=$(ls -A "$candidate" 2>/dev/null || true)
        if [[ -n "$contents" ]]; then
            return 0
        fi
    done
    return 1
}

# Virtualmin ships Options +SymLinksIfOwnerMatch. That 403s the one
# cross-owner link public/templates -> root-owned shared assets.
# favicon and /build stay real domain-owned copies and do not need this.
enable_shared_template_follow_symlinks() {
    local vh prev_nullglob
    local -a matches=()
    if [[ ! -d /etc/apache2/sites-available ]]; then
        log "No /etc/apache2/sites-available — FollowSymLinks not applied for $DOMAIN"
        return 0
    fi
    # shopt -p exits 1 when the option is off. Do not let set -e abort the install.
    prev_nullglob=$(shopt -p nullglob || true)
    shopt -s nullglob
    matches=(/etc/apache2/sites-available/*"${DOMAIN}"*)
    eval "$prev_nullglob"
    if [[ ${#matches[@]} -eq 0 ]]; then
        log "No Apache vhost for $DOMAIN — FollowSymLinks not applied"
        return 0
    fi
    for vh in "${matches[@]}"; do
        if grep -q '+SymLinksIfOwnerMatch' "$vh"; then
            sed -i 's/+SymLinksIfOwnerMatch/+FollowSymLinks/g' "$vh"
            log "vhost $vh: Options +FollowSymLinks (shared template assets)"
        else
            log "vhost $vh: SymLinksIfOwnerMatch not present"
        fi
    done
}

# ---------------------------------------------------------------
# AI Live-Edit SSE stream: raise the mod_fcgid FastCGI timeouts
# ---------------------------------------------------------------
# The Live-Edit AI chat (/api/ai/agent-chat-stream) is a long-lived
# Server-Sent-Events stream that waits on cloud inference. Virtualmin
# derives IPCCommTimeout from PHP max_execution_time + 1 (= 31s); if a
# single inference stays silent longer than that, mod_fcgid kills the
# FastCGI connection -> Apache 500 -> "Sorry, something went wrong".
# Raise IPCCommTimeout and FcgidIOTimeout to 300s in BOTH the :80 and
# :443 VirtualHost blocks. These directives are ONLY valid in server /
# virtualhost context (never <Location>/<Directory>), and a per-vhost
# value overrides the global, so they are set per-vhost. Idempotent and
# soft-fail (the install already succeeded); Virtualmin also reloads
# Apache again at the end of domain creation.
AI_STREAM_FCGID_TIMEOUT="${AI_STREAM_FCGID_TIMEOUT:-300}"
AI_MEMORY_LIMIT="${AI_MEMORY_LIMIT:-2G}"
# Apache mpm_event scoreboard headroom. With long-held fcgid backends (AI SSE
# builds, SSO logins), the default ServerLimit 24 fills the process scoreboard
# before MaxRequestWorkers is reached -> "AH03490: scoreboard is full" -> EVERY
# vhost hangs (global outage). Give the scoreboard real headroom so held
# workers can't lock the whole server out.
MPM_SERVER_LIMIT="${MPM_SERVER_LIMIT:-50}"
MPM_MAX_WORKERS="${MPM_MAX_WORKERS:-1250}"
MPM_GRACEFUL_SHUTDOWN="${MPM_GRACEFUL_SHUTDOWN:-30}"
ai_stream_fcgid_timeout() {
    local vh prev_nullglob vh_changed changed=0
    local -a matches=()
    local t="$AI_STREAM_FCGID_TIMEOUT"
    # DURABLE path: Virtualmin DERIVES FcgidIOTimeout from PHP
    # max_execution_time + 1 (php-lib.pl) and rewrites it on every vhost
    # regen (SSL, feature toggles, template re-apply). A raw sed on the
    # vhost is therefore wiped by the next regen. Set max_execution_time
    # in Virtualmin's own state so the derivation yields (t-1)+1 = t and
    # SURVIVES regens. The sed below stays as an immediate belt (brings the
    # currently-running config up before Virtualmin's own reload).
    if command -v virtualmin >/dev/null 2>&1; then
        local mx=$(( t > 1 ? t - 1 : t ))
        if virtualmin modify-php-ini --domain "$DOMAIN" \
                --ini-name max_execution_time --ini-value "$mx" >/dev/null 2>&1; then
            log "vhost $DOMAIN: PHP max_execution_time=${mx} -> Virtualmin derives FcgidIOTimeout ${t} (durable)"
        virtualmin modify-php-ini --domain "$DOMAIN" --ini-name memory_limit --ini-value "${AI_MEMORY_LIMIT:-2G}" >/dev/null 2>&1 && log "vhost $DOMAIN: PHP memory_limit=${AI_MEMORY_LIMIT:-2G} (AI full-site builds peak ~150M; 128M OOMs the live-edit AI stream)" || true
        else
            log "vhost $DOMAIN: virtualmin modify-php-ini failed - relying on sed fallback"
        fi
    fi
    if [[ ! -d /etc/apache2/sites-available ]]; then
        log "No /etc/apache2/sites-available - AI-stream fcgid timeout not applied for $DOMAIN"
        return 0
    fi
    prev_nullglob=$(shopt -p nullglob || true)
    shopt -s nullglob
    matches=(/etc/apache2/sites-available/*"${DOMAIN}"*)
    eval "$prev_nullglob"
    if [[ ${#matches[@]} -eq 0 ]]; then
        log "No Apache vhost for $DOMAIN - AI-stream fcgid timeout not applied"
        return 0
    fi
    for vh in "${matches[@]}"; do
        vh_changed=0
        # Bump an existing IPCCommTimeout (the Virtualmin default is 31) to t,
        # in every VirtualHost block. If none exists, add one before each
        # closing </VirtualHost> tag.
        if grep -qE '^[[:space:]]*IPCCommTimeout[[:space:]]+[0-9]+' "$vh"; then
            if ! grep -qE "^[[:space:]]*IPCCommTimeout[[:space:]]+${t}([[:space:]]|\$)" "$vh"; then
                sed -i -E "s/^([[:space:]]*)IPCCommTimeout[[:space:]]+[0-9].*/\\1IPCCommTimeout ${t}/" "$vh"
                vh_changed=1
            fi
        else
            sed -i -E "s#^([[:space:]]*)</VirtualHost>#\\1    IPCCommTimeout ${t}\\n\\1</VirtualHost>#" "$vh"
            vh_changed=1
        fi
        # Ensure FcgidIOTimeout is present (add right after each IPCCommTimeout),
        # or bump it to t if an older/lower value is present.
        if ! grep -qE '^[[:space:]]*FcgidIOTimeout[[:space:]]+[0-9]+' "$vh"; then
            sed -i -E "/^[[:space:]]*IPCCommTimeout[[:space:]]+[0-9]+/a\\    FcgidIOTimeout ${t}" "$vh"
            vh_changed=1
        elif ! grep -qE "^[[:space:]]*FcgidIOTimeout[[:space:]]+${t}([[:space:]]|\$)" "$vh"; then
            sed -i -E "s/^([[:space:]]*)FcgidIOTimeout[[:space:]]+[0-9].*/\\1FcgidIOTimeout ${t}/" "$vh"
            vh_changed=1
        fi
        if [[ "$vh_changed" -eq 1 ]]; then
            changed=1
            log "vhost $vh: IPCCommTimeout/FcgidIOTimeout set to ${t}s (AI SSE stream)"
        else
            log "vhost $vh: AI-stream fcgid timeout already ${t}s"
        fi
    done
    # Apply immediately if the config is valid; Virtualmin reloads again at
    # the end of create, so a transient failure here is non-fatal.
    if [[ "$changed" -eq 1 ]]; then
        if apache2ctl configtest >/dev/null 2>&1; then
            systemctl reload apache2 >/dev/null 2>&1 \
                || apache2ctl graceful >/dev/null 2>&1 \
                || log "Apache reload failed - Virtualmin will reload at end of create"
        else
            log "Apache configtest failed - leaving reload to Virtualmin"
        fi
    fi
    return 0
}

# ---------------------------------------------------------------
# AI Live-Edit SSE stream: raise mod_fcgid timeouts GLOBALLY too
# ---------------------------------------------------------------
# Per-vhost timeouts (ai_stream_fcgid_timeout, above) are the primary
# knob, but Virtualmin REGENERATES a domain's vhost on later operations
# (SSL renewal, feature toggles, template re-apply) and resets
# FcgidIOTimeout to its 31s default -> the AI swarm lanes (long SSE
# waits on cloud inference before the first token) exceed 31s ->
# mod_fcgid kills the FastCGI connection -> Apache 500 ("lane failed").
# The GLOBAL mod_fcgid conf is never touched by Virtualmin, so set the
# timeouts there as a durable floor for every domain (a per-vhost value
# still overrides it when present). Idempotent and soft-fail.
ensure_global_fcgid_timeout() {
    local t="$AI_STREAM_FCGID_TIMEOUT" c=/etc/apache2/mods-available/fcgid.conf d changed=0
    [[ -f "$c" ]] || { log "No $c - global fcgid timeout not applied"; return 0; }
    for d in IPCCommTimeout FcgidIOTimeout FcgidBusyTimeout; do
        if grep -qiE "^[[:space:]]*${d}[[:space:]]+[0-9]+" "$c"; then
            if ! grep -qiE "^[[:space:]]*${d}[[:space:]]+${t}([[:space:]]|\$)" "$c"; then
                sed -i -E "s/^([[:space:]]*)${d}[[:space:]]+[0-9].*/\\1${d} ${t}/I" "$c"
                changed=1
            fi
        elif grep -qiE '^[[:space:]]*FcgidConnectTimeout' "$c"; then
            sed -i -E "0,/^([[:space:]]*)FcgidConnectTimeout.*/s//&\n\\1${d} ${t}/I" "$c"
            changed=1
        else
            sed -i -E "0,/<IfModule[[:space:]]+mod_fcgid\.c>/s//&\n  ${d} ${t}/" "$c"
            changed=1
        fi
    done
    # FcgidOutputBufferSize defaults to 65536 — mod_fcgid buffers up to 64KB of
    # script output before flushing to Apache, so an SSE stream (AI Live-Edit)
    # "loads forever then dumps a big pile of text" instead of streaming frame by
    # frame (the app's X-Accel-Buffering:no only affects nginx, not fcgid). Force
    # it to 0 so every token/tool frame flushes immediately.
    if grep -qiE "^[[:space:]]*FcgidOutputBufferSize" "$c"; then
        if ! grep -qiE "^[[:space:]]*FcgidOutputBufferSize[[:space:]]+0([[:space:]]|\$)" "$c"; then
            sed -i -E "s/^([[:space:]]*)FcgidOutputBufferSize[[:space:]]+[0-9].*/\\1FcgidOutputBufferSize 0/I" "$c"
            changed=1
        fi
    else
        sed -i -E "0,/<IfModule[[:space:]]+mod_fcgid\.c>/s//&\n  FcgidOutputBufferSize 0/" "$c"
        changed=1
    fi
    if [[ "$changed" -eq 1 ]]; then
        if apache2ctl configtest >/dev/null 2>&1; then
            systemctl reload apache2 >/dev/null 2>&1 \
                || apache2ctl graceful >/dev/null 2>&1 \
                || log "Apache reload failed after global fcgid timeout change"
            log "Global mod_fcgid timeouts ensured at ${t}s (durable AI SSE floor)"
        else
            log "Global fcgid configtest failed - reverting not needed, left for review"
        fi
    else
        log "Global mod_fcgid timeouts already ${t}s"
    fi
    return 0
}

# ---------------------------------------------------------------
# Apache mpm_event scoreboard headroom (prevents global AH03490 hang)
# ---------------------------------------------------------------
# mpm_event caps the number of server PROCESSES at ServerLimit. A process in
# graceful-finishing state still occupies a scoreboard slot, and a request
# waiting on a slow/hung fcgid backend holds a worker thread for up to
# FcgidIOTimeout (300s here). Under AI SSE builds + SSO-login churn the default
# ServerLimit 24 is exhausted long before MaxRequestWorkers, Apache logs
# "AH03490: scoreboard is full, not at MaxRequestWorkers. Increase ServerLimit"
# and stops serving EVERY vhost (a full outage, even though Apache is "active").
# Virtualmin never touches mpm_event.conf, so raise the limits here as a durable
# floor. Idempotent and soft-fail. GracefulShutdownTimeout forces lingering
# children to release their scoreboard slot quickly instead of holding it.
ensure_apache_mpm_headroom() {
    local c=/etc/apache2/mods-available/mpm_event.conf changed=0
    [[ -f "$c" ]] || { log "No $c - mpm headroom not applied"; return 0; }

    _mpm_set() { # directive value
        local d="$1" v="$2"
        if grep -qiE "^[[:space:]]*${d}[[:space:]]+[0-9]+" "$c"; then
            if ! grep -qiE "^[[:space:]]*${d}[[:space:]]+${v}([[:space:]]|\$)" "$c"; then
                sed -i -E "s/^([[:space:]]*)${d}[[:space:]]+[0-9].*/\\1${d} ${v}/I" "$c"
                changed=1
            fi
        else
            # Insert inside the mpm_event IfModule block (fall back to EOF).
            if grep -qiE '<IfModule[[:space:]]+mpm_event' "$c"; then
                sed -i -E "0,/<IfModule[[:space:]]+mpm_event[^>]*>/s//&\n    ${d} ${v}/" "$c"
            else
                printf '%s %s\n' "$d" "$v" >>"$c"
            fi
            changed=1
        fi
    }

    # ServerLimit must be set before MaxRequestWorkers for Apache to honour it.
    _mpm_set ServerLimit "$MPM_SERVER_LIMIT"
    _mpm_set MaxRequestWorkers "$MPM_MAX_WORKERS"
    _mpm_set GracefulShutdownTimeout "$MPM_GRACEFUL_SHUTDOWN"

    if [[ "$changed" -eq 1 ]]; then
        if apache2ctl configtest >/dev/null 2>&1; then
            # A ServerLimit change needs a full restart (reload/graceful cannot
            # grow the scoreboard); fall back to reload if restart is unavailable.
            systemctl restart apache2 >/dev/null 2>&1 \
                || systemctl reload apache2 >/dev/null 2>&1 \
                || log "Apache restart failed after mpm headroom change"
            log "Apache mpm_event headroom ensured (ServerLimit ${MPM_SERVER_LIMIT}, MaxRequestWorkers ${MPM_MAX_WORKERS})"
        else
            log "mpm_event configtest failed - left for review (no reload)"
        fi
    else
        log "Apache mpm_event headroom already set"
    fi
    return 0
}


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

    # public/ — per-domain copy of favicon, /build, index.php and the other
    # small static files. Those must stay domain-owned: Virtualmin's
    # default Options +SymLinksIfOwnerMatch 403s a domain-user symlink
    # at a root-owned shared file, and that 403 kills the admin panel
    # and LiveEdit (admin-app-*.js, live-edit-app-*.js).
    #
    # The large, read-only SHARED asset dirs are the exception. A full
    # per-site copy is ~1.2GB for templates alone plus ~97MB more for
    # vendor/modules/js/packages/css/fonts/live-edit-quick-settings —
    # byte-identical across every site. After the copy below, each of
    # those directories is replaced with a symlink to the shared tree
    # and the vhost is switched to +FollowSymLinks (see
    # enable_shared_template_follow_symlinks) so Apache serves the
    # cross-owner links. This also means a shared-tree update (e.g. a
    # rebuilt admin/LiveEdit bundle) reaches EVERY site at once, with no
    # per-site redeploy. storage/ stays a real per-domain dir.
    if [[ ! -d "$INSTALL_PATH/public" ]]; then
        cp -a "$SHARED_PATH/public" "$INSTALL_PATH/public"
    fi

    # Replace each shared static dir with a symlink. rm without a trailing
    # slash so a symlink is unlinked and the shared tree is never deleted.
    # SHARED_PUBLIC_DIRS is intentionally scoped: these are build/code assets
    # with no per-site state (unlike storage/, userfiles/media, config/).
    if [[ -d "$INSTALL_PATH/public" ]]; then
        SHARED_PUBLIC_DIRS="templates vendor modules js packages css fonts live-edit-quick-settings"
        for shared_dir in $SHARED_PUBLIC_DIRS; do
            [[ -d "$SHARED_PATH/public/$shared_dir" ]] || continue
            local_dir="$INSTALL_PATH/public/$shared_dir"
            shared_dir_path="$SHARED_PATH/public/$shared_dir"
            if [[ -L "$local_dir" && "$(readlink "$local_dir")" == "$shared_dir_path" ]]; then
                log "public/$shared_dir already symlinked to $shared_dir_path"
            else
                rm -rf "$local_dir"
                ln -s "$shared_dir_path" "$local_dir"
                log "public/$shared_dir → $shared_dir_path"
            fi
            chown -h "$DOMAIN_USER:$DOMAIN_GROUP" "$local_dir"
            USE_SHARED_TEMPLATES=1
        done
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
mkdir -p "$INSTALL_PATH/storage/app/public"

# public/storage MUST point at THIS domain's storage/app/public, not the
# shared tree's. The per-site public/ is created by copying the shared tree
# (cp -a, in both standalone and symlink modes), which preserves the shared
# public/storage symlink's ABSOLUTE target (…/latest/storage/app/public).
# Microweber serves userfiles at site_url('storage/userfiles/…') and every
# uploaded/restored image lives under the per-domain storage/app/public, so
# a public/storage that still points at the shared tree makes all media 404
# (not in the shared tree) or 403 (Apache +SymLinksIfOwnerMatch on the
# root-owned shared target). Re-point it to the domain-owned storage.
rm -rf "$INSTALL_PATH/public/storage"
ln -s "$INSTALL_PATH/storage/app/public" "$INSTALL_PATH/public/storage"
chown -h "$DOMAIN_USER:$DOMAIN_GROUP" "$INSTALL_PATH/public/storage"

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
# Without --default-content the non-lazy installer leaves the DB empty (0
# pages, 0 media) and the site renders blank. Ship the default template's
# starter content + images unless the caller explicitly opted out with "0".
# Only bake generic default content into microweber:install. For a SPECIFIC
# template we import its content as a separate post-migrate step below — see
# the long note there — so the structure-restore never runs against a partial
# mid-install schema and roll back the whole thing.
if [[ "$WITH_DEFAULT_CONTENT" != "0" && ( -z "$TEMPLATE" || "$TEMPLATE" == "default" ) ]]; then
    MW_INSTALL_ARGS+=(--default-content=1)
fi

sudo -u "$DOMAIN_USER" -H \
    APP_URL="https://${DOMAIN}" \
    "$PHP_BIN" "$INSTALL_PATH/artisan" microweber:install \
    "${MW_INSTALL_ARGS[@]}" 2>&1 | sed 's/^/[mw:install] /' \
    || log "microweber:install reported non-zero — files are laid out, operator can finish via https://${DOMAIN}/"

# Apply the FULL migration set. microweber:install migrates only the core schema
# (~75 of ~248 migrations); module/package migrations (e.g. media.is_synced_to_cdn,
# and the content table on some configs) are NOT run. Without them, any later
# content import creates tables via build_tables inside a transaction and then dies
# on a model-injected column, rolling the import back and leaving core tables
# MISSING -> every page 500s. migrate --force is idempotent and completes the schema
# so blank, default AND template sites are all fully provisioned.
log "Running full migrate --force for $DOMAIN (completes module/package schema)"
sudo -u "$DOMAIN_USER" -H "$PHP_BIN" "$INSTALL_PATH/artisan" migrate --force 2>&1 | sed 's/^/[mw:migrate] /' \
    || log "migrate --force reported non-zero (non-fatal)"

# The default-content import (mw_default_content.zip) of SOME templates carries a
# stale `current_template` option (the template it was cloned from, e.g. big /
# digital / human-resources), which overwrites the template microweber:install
# just selected — so the site renders the WRONG template. Re-assert the requested
# template as the last word so the chosen design always wins.
if [[ -n "$TEMPLATE" && "$TEMPLATE" != "default" ]]; then
    log "Re-asserting current_template=$TEMPLATE (guards stale content-zip template option)"
    sudo -u "$DOMAIN_USER" -H "$PHP_BIN" "$INSTALL_PATH/artisan" \
        microweber:option --option_key=current_template --option_value="$TEMPLATE" --option_group=template \
        >/dev/null 2>&1 || log "current_template re-assert reported non-zero (non-fatal)"
fi

# Enable every bundled template in the activator statuses file. microweber:
# install sets the `current_template` option but does NOT enable that template
# in storage/templates_statuses.json, and on a fresh per-site DB the templates
# activation table is absent — so the activator falls back to the statuses file,
# which lists only the base template. The active template's view namespace
# (templates.<name>) is then never registered and EVERY frontend page 500s with
# "No hint path defined for [templates.<name>]". Seed the file with every
# on-disk template enabled (matches a fully-scanned install) so the active
# template — and any the user later switches to — resolves.
log "Enabling bundled templates in templates_statuses.json for $DOMAIN"
sudo -u "$DOMAIN_USER" -H "$PHP_BIN" -r '
$base = $argv[1];
$dir  = $base . "/Templates";
$out  = array();
if (is_dir($dir)) {
    foreach (scandir($dir) as $t) {
        if ($t === "." || $t === ".." || $t[0] === ".") continue;
        if (is_dir($dir . "/" . $t)) $out[$t] = true;
    }
}
if ($out) {
    file_put_contents($base . "/storage/templates_statuses.json", json_encode($out, JSON_PRETTY_PRINT));
    fwrite(STDOUT, "enabled: " . implode(",", array_keys($out)) . "\n");
}
' "$INSTALL_PATH" 2>&1 | sed 's/^/[mw:templates] /' \
    || log "templates_statuses.json seed reported non-zero (non-fatal)"

# Import the requested template's default content as a SEPARATE step, on the
# now fully-migrated (blank) DB. Baking it into microweber:install
# (--default-content=1 --template=X) ran the structure-restore against a
# partial mid-install schema: a model-injected column (media.is_synced_to_cdn)
# had no matching table column, the row insert threw, the restore transaction
# rolled back, and core tables (content, media) were left MISSING — 500ing the
# whole site. A blank install migrates the full schema first, so this import
# succeeds. Mirrors the prepared-pool claim path (blank build + applyTemplate).
if [[ "$WITH_DEFAULT_CONTENT" != "0" && -n "$TEMPLATE" && "$TEMPLATE" != "default" ]]; then
    log "Importing default content for template $TEMPLATE (separate post-migrate step)"
    sudo -u "$DOMAIN_USER" -H "$PHP_BIN" "$INSTALL_PATH/artisan" \
        mw:install-template-content --template="$TEMPLATE" --activate 2>&1 | sed 's/^/[mw:content] /' \
        || log "mw:install-template-content $TEMPLATE reported non-zero (non-fatal)"
fi

# Publish the active template's assets (resources/assets -> public/templates/
# <slug>) when this install has its own public/templates copy. Once that
# directory is a symlink into the shared tree, a per-site publish would
# write through the link into the root-owned tree (and fail as the domain
# user). DownloadMicroweber publishes every template there after the
# branch build; skip this step when that asset is already present.
if [[ -n "$TEMPLATE" && "$TEMPLATE" != "default" ]]; then
    if shared_template_asset_ready "$TEMPLATE"; then
        log "Skipping template:publish $TEMPLATE — shared tree already has the asset"
    elif [[ "$USE_SHARED_TEMPLATES" -eq 1 ]]; then
        log "Skipping template:publish $TEMPLATE — public/templates is the shared symlink and $SHARED_PATH/public/templates/$TEMPLATE is not published yet"
    else
        log "Publishing template assets for $TEMPLATE"
        sudo -u "$DOMAIN_USER" -H "$PHP_BIN" "$INSTALL_PATH/artisan" template:publish "$TEMPLATE" 2>&1 \
            | sed 's/^/[mw:publish] /' || log "template:publish $TEMPLATE reported non-zero (non-fatal)"
    fi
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
# 3b. Operator env vars (AI / image providers, etc.)
# ---------------------------------------------------------------
# A freshly-provisioned site must get the cluster-wide operator env
# vars (AI provider, image provider, ...) written into its .env now,
# so the AI editor works on first login instead of showing "AI isn't
# set up" until the site is registered + swept by the all-installs
# fan-out. Applied via the manager app's single-path mode, which
# rewrites the idempotent ### MW_ENV_VARS_APPLY ### marker block. A
# no-op if the manager app or the Setting is absent.
MW_PLUGIN_APP="${MW_PLUGIN_APP:-/usr/share/microweber/virtualmin-plugin}"
if [[ -f "$MW_PLUGIN_APP/artisan" ]]; then
    PLUGIN_OWNER="$(stat -c %U "$MW_PLUGIN_APP/artisan" 2>/dev/null || echo root)"
    log "Applying operator env vars to $INSTALL_PATH/.env (manager: $MW_PLUGIN_APP)"
    sudo -u "$PLUGIN_OWNER" "$PHP_BIN" "$MW_PLUGIN_APP/artisan" microweber:apply-env-vars --path="$INSTALL_PATH" \
        2>&1 | sed 's/^/[mw:env] /' \
        || log "apply-env-vars reported non-zero (non-fatal)"
else
    log "Manager app not found at $MW_PLUGIN_APP - skipping operator env-var apply"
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

# chown -R does not follow the templates symlink into the shared tree
# (GNU chown -P). Re-apply -h so the link itself stays domain-owned,
# then allow Apache to serve that cross-owner link.
if [[ "$USE_SHARED_TEMPLATES" -eq 1 && -L "$INSTALL_PATH/public/templates" ]]; then
    chown -h "$DOMAIN_USER:$DOMAIN_GROUP" "$INSTALL_PATH/public/templates"
    enable_shared_template_follow_symlinks
fi

ai_stream_fcgid_timeout
ensure_global_fcgid_timeout
ensure_apache_mpm_headroom
log "Microweber installed successfully for $DOMAIN"

#!/usr/bin/env bash
# install.sh — one-shot release-bootstrap for virtualmin-microweber.
#
# This is the curl|bash entry point an operator runs on a fresh
# Virtualmin host without first cloning the repo:
#
#   curl -sSL https://raw.githubusercontent.com/<owner>/<repo>/main/scripts/install.sh \
#      | sudo bash
#
# What it does, in order:
#   1. Downloads the latest .wbm.gz release artifact (or the
#      version specified via --version) plus its .sha256 sidecar
#      from a configurable mirror (GitHub releases by default).
#   2. Verifies the SHA-256 checksum.
#   3. Untars the archive into Webmin's modules dir
#      (/usr/share/webmin on Debian, /usr/libexec/webmin on RHEL).
#   4. Appends `virtualmin-microweber` to the
#      `/etc/webmin/virtual-server/config` plugins= line so
#      Virtualmin treats us as a real feature.
#   5. Restarts webmin.
#   6. Drops an apache2 systemd override ProtectHome=false. Ubuntu
#      26.04 ships ProtectHome=read-only, which 500s every site
#      under /home with "Read-only file system".
#   7. Runs the operator's own scripts/verify-plugin-registration.sh
#      against the installed copy so the operator gets the same
#      green tree the maintainer sees in CI.
#
# With --with-dashboard it ALSO clones this repo and chains into
# scripts/install-microweber-manager.sh to stand up the Laravel
# dashboard at :8443. Defaults to plugin-only because most folks
# install the dashboard separately or don't want it at all.
#
# Usage:
#   sudo install.sh                              # plugin-only, latest
#   sudo install.sh --version=1.0.1              # plugin-only, pinned
#   sudo install.sh --with-dashboard             # plugin + dashboard
#   sudo install.sh --mirror=https://my.cdn/path # private mirror
#   sudo install.sh --archive=/tmp/local.wbm.gz  # use a local .wbm.gz
#
# Exit code 0 on full success, non-zero on the first failed step.

set -euo pipefail

# ---------------------------------------------------------------
# Defaults
# ---------------------------------------------------------------
readonly MODULE_NAME="virtualmin-microweber"
readonly DEFAULT_REPO="boksiora/virtualmin-plugin"     # github owner/repo
readonly DEFAULT_BRANCH="main"

VERSION=""                  # empty = "latest" via GitHub releases API
MIRROR=""                   # empty = use GitHub releases for the repo
ARCHIVE_LOCAL=""            # use a local .wbm.gz instead of downloading
WITH_DASHBOARD=0
SKIP_VERIFY=0
REPO_URL=""                 # overrides DEFAULT_REPO when given
DASHBOARD_CLONE_DIR="/opt/virtualmin-microweber"

for arg in "$@"; do
    case "$arg" in
        --version=*)              VERSION="${arg#*=}" ;;
        --mirror=*)               MIRROR="${arg#*=}" ;;
        --archive=*)              ARCHIVE_LOCAL="${arg#*=}" ;;
        --with-dashboard)         WITH_DASHBOARD=1 ;;
        --skip-verify)            SKIP_VERIFY=1 ;;
        --repo=*)                 REPO_URL="${arg#*=}" ;;
        --dashboard-clone-dir=*)  DASHBOARD_CLONE_DIR="${arg#*=}" ;;
        -h|--help)                sed -n '1,42p' "$0"; exit 0 ;;
        *)                        echo "Unknown argument: $arg" >&2; exit 1 ;;
    esac
done

[[ $EUID -eq 0 ]] || { echo "Must run as root (try: sudo $0 $*)" >&2; exit 1; }

REPO_URL="${REPO_URL:-https://github.com/${DEFAULT_REPO}}"

# ---------------------------------------------------------------
# Logging helpers
# ---------------------------------------------------------------
log()  { printf '\033[1;34m[install]\033[0m %s\n' "$*"; }
ok()   { printf '  \033[1;32m✓\033[0m %s\n' "$*"; }
fail() { printf '  \033[1;31m✗\033[0m %s\n' "$*" >&2; exit 1; }

# Ubuntu 26.04 apache2 ships ProtectHome=read-only. PHP then cannot
# write sites under /home and every vhost returns 500
# "Read-only file system". The drop-in is exactly:
#   [Service]
#   ProtectHome=false
# MW_APACHE_PROTECTHOME_DROPIN overrides the path (tests). systemctl
# runs only for the real apache2 drop-in path.
apply_apache_protecthome() {
    local dropin="${MW_APACHE_PROTECTHOME_DROPIN:-/etc/systemd/system/apache2.service.d/override.conf}"
    local dir changed=0
    dir="$(dirname "$dropin")"
    if [[ -f "$dropin" ]] && grep -qE '^[[:space:]]*ProtectHome=false[[:space:]]*$' "$dropin"; then
        ok "apache2 ProtectHome=false already set ($dropin)"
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
    ok "apache2 ProtectHome=false written to $dropin"
    if [[ "$changed" -eq 1 && "$dropin" == "/etc/systemd/system/apache2.service.d/override.conf" ]]; then
        if command -v systemctl >/dev/null 2>&1; then
            systemctl daemon-reload || log "systemctl daemon-reload failed (non-fatal)"
            systemctl try-restart apache2 || log "apache2 try-restart failed (non-fatal)"
        fi
    fi
}

# Grant module access in the Webmin ACL so root — and every admin who
# already manages Virtualmin's virtual-server module — can open the module.
# Without this, Webmin denies a freshly-untarred module with
# "User root is not allowed to use the Microweber CMS Manager module"
# because it is missing from their line in webmin.acl. Idempotent: a
# re-run that already granted it is a no-op. (The .wbm.gz also ships a
# postinstall.pl that does the same via install-module.pl; this covers the
# curl|bash / file-copy path, which never runs postinstall.pl.)
grant_module_acl() {
    local acl="$WEBMIN_CONFIG_DIR/webmin.acl"
    [[ -f "$acl" ]] || { log "webmin.acl not found at $acl — skipping ACL grant"; return 0; }
    if awk -F: -v m="$MODULE_NAME" \
        '/^root:/{n=split($2,a," ");for(i=1;i<=n;i++)if(a[i]==m){f=1}}END{exit f?0:1}' "$acl"; then
        ok "$MODULE_NAME already granted in webmin.acl"
        return 0
    fi
    cp -a "$acl" "${acl}.bak.$(date +%Y%m%d%H%M%S)" 2>/dev/null || true
    awk -v m="$MODULE_NAME" '
        /^[^:]+:/ {
            colon = index($0, ":")
            user  = substr($0, 1, colon-1)
            rest  = substr($0, colon+1)
            n = split(rest, a, /[ \t]+/)
            has_m = 0; has_vs = 0
            for (i=1;i<=n;i++) { if(a[i]==m)has_m=1; if(a[i]=="virtual-server")has_vs=1 }
            if ((user=="root" || has_vs) && !has_m) {
                sub(/[ \t]*$/, "", $0); print $0 " " m; next
            }
        }
        { print }
    ' "$acl" > "${acl}.tmp" && mv "${acl}.tmp" "$acl" \
        && ok "Granted $MODULE_NAME in webmin.acl (root + virtual-server admins)" \
        || { log "Could not rewrite $acl — grant it by hand"; rm -f "${acl}.tmp"; }
}

# ---------------------------------------------------------------
# Detect Webmin paths
# ---------------------------------------------------------------
log "Detecting Webmin installation"
WEBMIN_ROOT=""
for p in /usr/libexec/webmin /usr/share/webmin; do
    [[ -d "$p" ]] && { WEBMIN_ROOT="$p"; break; }
done
[[ -n "$WEBMIN_ROOT" ]] || fail "Webmin not found (looked in /usr/libexec/webmin + /usr/share/webmin)"
ok "Webmin root: $WEBMIN_ROOT"

WEBMIN_CONFIG_DIR="/etc/webmin"
[[ -d "$WEBMIN_CONFIG_DIR/virtual-server" ]] \
    || fail "Virtualmin's virtual-server module not found at $WEBMIN_CONFIG_DIR/virtual-server"
ok "Virtualmin config: $WEBMIN_CONFIG_DIR/virtual-server"

# ---------------------------------------------------------------
# Resolve the version + URL we'll fetch
# ---------------------------------------------------------------
WORK_DIR="$(mktemp -d /tmp/mw-install-XXXXXX)"
trap 'rm -rf "$WORK_DIR"' EXIT

ARCHIVE=""
SHA_FILE=""

if [[ -n "$ARCHIVE_LOCAL" ]]; then
    log "Using local archive: $ARCHIVE_LOCAL"
    [[ -r "$ARCHIVE_LOCAL" ]] || fail "Archive not readable: $ARCHIVE_LOCAL"
    ARCHIVE="$ARCHIVE_LOCAL"
    SHA_FILE="${ARCHIVE_LOCAL}.sha256"
    [[ -r "$SHA_FILE" ]] || SHA_FILE=""    # optional for local
else
    if [[ -z "$VERSION" ]]; then
        log "Resolving latest release from GitHub"
        if ! command -v curl >/dev/null 2>&1; then
            fail "curl is required for downloading"
        fi
        # Strip the github URL down to owner/repo for the API call.
        repo_short=$(printf '%s\n' "$REPO_URL" \
            | sed -E 's|^https?://github.com/||; s|\.git$||; s|/$||')
        api="https://api.github.com/repos/${repo_short}/releases/latest"
        VERSION=$(curl -fsSL "$api" 2>/dev/null \
                  | grep -E '"tag_name":' | head -1 \
                  | sed -E 's/.*"tag_name": *"v?([^"]+)".*/\1/')
        [[ -n "$VERSION" ]] || fail "Could not resolve latest release tag from $api"
        ok "Latest release: $VERSION"
    fi

    if [[ -n "$MIRROR" ]]; then
        archive_url="${MIRROR%/}/${MODULE_NAME}-${VERSION}.wbm.gz"
        sha_url="${archive_url}.sha256"
    else
        archive_url="${REPO_URL}/releases/download/v${VERSION}/${MODULE_NAME}-${VERSION}.wbm.gz"
        sha_url="${archive_url}.sha256"
    fi

    log "Downloading $archive_url"
    ARCHIVE="$WORK_DIR/${MODULE_NAME}-${VERSION}.wbm.gz"
    SHA_FILE="${ARCHIVE}.sha256"
    curl -fsSL -o "$ARCHIVE"  "$archive_url"  || fail "Download failed: $archive_url"
    curl -fsSL -o "$SHA_FILE" "$sha_url" 2>/dev/null \
        || { log "No .sha256 sidecar at $sha_url (continuing without)"; SHA_FILE=""; }
    ok "Downloaded $(du -h "$ARCHIVE" | cut -f1)"
fi

# ---------------------------------------------------------------
# Verify checksum (skippable for development)
# ---------------------------------------------------------------
if [[ $SKIP_VERIFY -eq 0 && -n "$SHA_FILE" && -r "$SHA_FILE" ]]; then
    if ! command -v sha256sum >/dev/null 2>&1; then
        fail "sha256sum not available — install coreutils or rerun with --skip-verify"
    fi
    log "Verifying SHA-256"
    expected=$(awk '{print $1}' "$SHA_FILE")
    actual=$(sha256sum "$ARCHIVE" | awk '{print $1}')
    if [[ "$expected" != "$actual" ]]; then
        fail "checksum mismatch — expected $expected got $actual"
    fi
    ok "checksum: $actual"
fi

# ---------------------------------------------------------------
# Untar into Webmin
# ---------------------------------------------------------------
log "Installing $MODULE_NAME into $WEBMIN_ROOT"
MODULE_DIR="$WEBMIN_ROOT/$MODULE_NAME"

# If a previous install is in place, back it up so the operator can
# roll back by hand if anything goes wrong.
if [[ -d "$MODULE_DIR" ]]; then
    backup="${MODULE_DIR}.backup.$(date +%Y%m%d%H%M%S)"
    log "Backing up existing install to $backup"
    mv "$MODULE_DIR" "$backup"
fi

tar -C "$WEBMIN_ROOT" -xzf "$ARCHIVE"
[[ -d "$MODULE_DIR" ]] || fail "Untar did not produce $MODULE_DIR"
ok "Files installed under $MODULE_DIR"

# ---------------------------------------------------------------
# Register with Virtualmin's plugins= line
# ---------------------------------------------------------------
log "Registering with Virtualmin"
VS_CONFIG="$WEBMIN_CONFIG_DIR/virtual-server/config"
[[ -f "$VS_CONFIG" ]] || fail "$VS_CONFIG not found"

if grep -qE "^plugins=.*\\b${MODULE_NAME}\\b" "$VS_CONFIG"; then
    ok "$MODULE_NAME already in plugins= line"
elif grep -q '^plugins=' "$VS_CONFIG"; then
    sed -i "s|^plugins=\(.*\)|plugins=\1 ${MODULE_NAME}|" "$VS_CONFIG"
    ok "Appended to existing plugins= line"
else
    echo "plugins=${MODULE_NAME}" >> "$VS_CONFIG"
    ok "Created plugins= line"
fi

# ---------------------------------------------------------------
# Grant module access in the Webmin ACL
# ---------------------------------------------------------------
log "Granting module access in the Webmin ACL"
grant_module_acl

# ---------------------------------------------------------------
# Restart webmin so the new module is picked up
# ---------------------------------------------------------------
log "Restarting webmin"
if systemctl restart webmin 2>/dev/null; then
    ok "webmin restarted via systemctl"
elif command -v service >/dev/null 2>&1 && service webmin restart 2>/dev/null; then
    ok "webmin restarted via service"
else
    log "Could not restart webmin automatically — please run 'sudo systemctl restart webmin'"
fi

# ---------------------------------------------------------------
# Verify the install
# ---------------------------------------------------------------
log "Verifying installation"
verify_script="$MODULE_DIR/../../$(basename "$0" .sh)-verify.sh"   # placeholder
# Prefer the real verifier from the cloned repo if --with-dashboard
# already cloned it; fall back to inline equivalent of the basic
# checks below. The real script lives at scripts/verify-plugin-registration.sh.
if [[ -x "$DASHBOARD_CLONE_DIR/scripts/verify-plugin-registration.sh" ]]; then
    "$DASHBOARD_CLONE_DIR/scripts/verify-plugin-registration.sh" \
        --webmin-root="$WEBMIN_ROOT" \
        --webmin-config-dir="$WEBMIN_CONFIG_DIR" || fail "verify failed"
else
    # Inline checks — file shape only, no service probe.
    for f in module.info virtualmin-microweber-lib.pl virtual_feature.pl \
             config config.info index.cgi lang/en help/intro.html \
             scripts/install-microweber.sh scripts/uninstall-microweber.sh \
             scripts/scan-installations.sh
    do
        [[ -e "$MODULE_DIR/$f" ]] || fail "required file missing: $MODULE_DIR/$f"
    done
    ok "all required files present"
    grep -qE "^plugins=.*\\b${MODULE_NAME}\\b" "$VS_CONFIG" \
        && ok "$MODULE_NAME in plugins= line" \
        || fail "$MODULE_NAME not in plugins= line"
fi

# ---------------------------------------------------------------
# Optional: install the dashboard too
# ---------------------------------------------------------------
if [[ $WITH_DASHBOARD -eq 1 ]]; then
    log "Installing dashboard (--with-dashboard)"
    if [[ ! -d "$DASHBOARD_CLONE_DIR" ]]; then
        command -v git >/dev/null 2>&1 || fail "git is required for --with-dashboard"
        log "Cloning $REPO_URL into $DASHBOARD_CLONE_DIR"
        git clone --depth=1 --branch="$DEFAULT_BRANCH" "$REPO_URL" "$DASHBOARD_CLONE_DIR" \
            || fail "git clone failed"
    fi
    # Also the dashboard update path. The manager script rsyncs the app
    # and runs `npm ci --include=dev && npm run build` so the Filament
    # panel theme exists under public/build. Node.js 22 is expected.
    "$DASHBOARD_CLONE_DIR/scripts/install-microweber-manager.sh" \
        --source="$DASHBOARD_CLONE_DIR"
fi

# ---------------------------------------------------------------
# Apache ProtectHome — sites under /home must be writable
# ---------------------------------------------------------------
log "Applying apache2 ProtectHome=false drop-in"
apply_apache_protecthome

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
log "Installation complete."
log "Webmin module: $MODULE_DIR"
if [[ $WITH_DASHBOARD -eq 1 ]]; then
    log "Dashboard: https://<host>:8443/admin"
    log "Webhook key (also written to ${DASHBOARD_CLONE_DIR}/.env):"
    if [[ -f "/usr/share/microweber/virtualmin-plugin/.env" ]]; then
        wk=$(grep '^VIRTUALMIN_WEBHOOK_KEY=' /usr/share/microweber/virtualmin-plugin/.env | cut -d= -f2-)
        log "  ${wk:-<not generated — check install-microweber-manager.sh log>}"
    fi
    log "Paste it into Webmin → Microweber CMS Manager → Module Config → Webhook key"
    log "First admin (mw:make-admin is non-interactive friendly; Filament's make:filament-user works too in a TTY):"
    log "  cd /usr/share/microweber/virtualmin-plugin && sudo -u root php artisan mw:make-admin"
    log "Seed the shared Microweber tree (required before any domain create):"
    log "  cd /usr/share/microweber/virtualmin-plugin && sudo -u root php artisan microweber:download"
    log "  watch: sudo tail -f /usr/share/microweber/virtualmin-plugin/storage/logs/queue-worker.log"
else
    log "Configure the webhook key in:"
    log "  Webmin → Microweber CMS Manager → Module Config"
    log "  (you will need a dashboard install for the webhook to land — re-run with --with-dashboard)"
fi
log "Full installation guide: docs/INSTALLATION.md in the repo."

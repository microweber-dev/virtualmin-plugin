#!/usr/bin/env bash
# test-plugin-on-target.sh
# End-to-end smoke test for the virtualmin-microweber plugin, intended to
# be run on a real Virtualmin host (Ubuntu 24.04 or AlmaLinux 9). Walks
# the full domain lifecycle: create → verify MW install → delete →
# verify cleanup.
#
# This script cannot be run on a plain dev box — it needs a functional
# Virtualmin installation and root access. The companion `validate-
# plugin.sh` handles offline checks that CI and release builds run.
#
# Usage (on the Virtualmin server):
#   sudo ./scripts/test-plugin-on-target.sh <test-domain> [--keep]
#
# Arguments:
#   <test-domain> : FQDN to create. Must not already exist. The script
#                   will delete it at the end unless --keep is given.
#   --keep        : skip cleanup on exit so you can inspect state.
#   --archive=PATH: install the plugin from a .wbm.gz instead of the
#                   current plugin/ source directory.

set -euo pipefail

TEST_DOMAIN=""
KEEP=0
ARCHIVE=""

for arg in "$@"; do
    case "$arg" in
        --keep)      KEEP=1 ;;
        --archive=*) ARCHIVE="${arg#*=}" ;;
        -h|--help)   sed -n '1,22p' "$0"; exit 0 ;;
        *)
            if [[ -z "$TEST_DOMAIN" ]]; then
                TEST_DOMAIN="$arg"
            else
                echo "Unknown argument: $arg" >&2
                exit 1
            fi
            ;;
    esac
done

[[ -n "$TEST_DOMAIN" ]] || { sed -n '1,22p' "$0"; exit 1; }
[[ $EUID -eq 0 ]]        || { echo "Must run as root" >&2; exit 1; }
command -v virtualmin >/dev/null 2>&1 || {
    echo "virtualmin CLI not found — is Virtualmin installed?" >&2
    exit 1
}

readonly REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
readonly MODULE_NAME="virtualmin-microweber"

# Resolve WEBMIN_ROOT — differs between distros.
WEBMIN_ROOT=""
for p in /usr/libexec/webmin /usr/share/webmin; do
    [[ -d "$p/virtual-server" ]] && { WEBMIN_ROOT="$p"; break; }
done
[[ -n "$WEBMIN_ROOT" ]] || { echo "Webmin root not found" >&2; exit 1; }
readonly MODULE_DIR="$WEBMIN_ROOT/$MODULE_NAME"

step()   { printf '\n\033[1;34m==\033[0m %s\n' "$*"; }
ok()     { printf '  \033[1;32m✓\033[0m %s\n' "$*"; }
fail()   { printf '  \033[1;31m✗\033[0m %s\n' "$*"; exit 1; }

# ---------------------------------------------------------------
# Cleanup trap — always delete the test domain unless --keep.
# ---------------------------------------------------------------
cleanup() {
    if [[ $KEEP -eq 1 ]]; then
        echo "Skipping cleanup (--keep set); domain left in place: $TEST_DOMAIN"
        return
    fi
    if virtualmin list-domains --name-only 2>/dev/null | grep -qx "$TEST_DOMAIN"; then
        echo "Cleaning up test domain $TEST_DOMAIN..."
        virtualmin delete-domain --domain "$TEST_DOMAIN" || true
    fi
}
trap cleanup EXIT

# ---------------------------------------------------------------
# 1. Install the plugin into Webmin
# ---------------------------------------------------------------
step "Installing plugin into $MODULE_DIR"
rm -rf "$MODULE_DIR"
mkdir -p "$MODULE_DIR"

if [[ -n "$ARCHIVE" ]]; then
    [[ -r "$ARCHIVE" ]] || fail "Archive not readable: $ARCHIVE"
    tar -C "$WEBMIN_ROOT" -xzf "$ARCHIVE"
    [[ -d "$MODULE_DIR" ]] || fail "Archive did not produce $MODULE_DIR"
else
    [[ -d "$REPO_ROOT/plugin" ]] || fail "plugin/ directory missing"
    cp -a "$REPO_ROOT/plugin/." "$MODULE_DIR/"
fi

chmod 755 "$MODULE_DIR"/*.cgi "$MODULE_DIR"/scripts/*.sh
ok "Files installed under $MODULE_DIR"

# Restart Webmin so the new module is picked up.
systemctl restart webmin
sleep 2
ok "webmin restarted"

# ---------------------------------------------------------------
# 2. Enable the feature globally in Virtualmin
# ---------------------------------------------------------------
step "Enabling plugin feature in Virtualmin"
if ! grep -q "^plugins=.*\b${MODULE_NAME}\b" /etc/webmin/virtual-server/config; then
    # Append to the plugins= line, creating it if missing.
    if grep -q "^plugins=" /etc/webmin/virtual-server/config; then
        sed -i "s|^plugins=\(.*\)|plugins=\1 ${MODULE_NAME}|" \
            /etc/webmin/virtual-server/config
    else
        echo "plugins=${MODULE_NAME}" >> /etc/webmin/virtual-server/config
    fi
    systemctl restart webmin
    sleep 2
fi
ok "feature registered in virtual-server config"

# ---------------------------------------------------------------
# 3. Create the test domain WITH the Microweber feature
# ---------------------------------------------------------------
step "Creating test domain $TEST_DOMAIN"
PASS="$(openssl rand -base64 16 | tr -d '/+=')"
virtualmin create-domain \
    --domain "$TEST_DOMAIN" \
    --pass "$PASS" \
    --plan "Default Plan" \
    --features-from-plan \
    --"${MODULE_NAME}" \
    2>&1 | sed 's/^/  /'

virtualmin list-domains --name-only | grep -qx "$TEST_DOMAIN" \
    || fail "domain was not created"
ok "domain created"

HOME_DIR="$(virtualmin list-domains --domain "$TEST_DOMAIN" --home-only | tr -d '\r\n')"
UNIX_USER="$(virtualmin list-domains --domain "$TEST_DOMAIN" --user-only | tr -d '\r\n')"
[[ -d "$HOME_DIR" ]] || fail "home directory missing: $HOME_DIR"
ok "home=$HOME_DIR user=$UNIX_USER"

# ---------------------------------------------------------------
# 4. Verify Microweber was installed
# ---------------------------------------------------------------
step "Verifying Microweber installation"
MW_DIR="$HOME_DIR/microweber"
[[ -d "$MW_DIR" ]] || fail "Microweber directory not created: $MW_DIR"
[[ -f "$MW_DIR/config/microweber.php" ]] || fail "config/microweber.php missing"
ok "install tree exists at $MW_DIR"

if [[ -L "$HOME_DIR/public_html" ]]; then
    target="$(readlink -f "$HOME_DIR/public_html")"
    [[ "$target" == "$MW_DIR/public" ]] \
        || fail "public_html → $target (expected $MW_DIR/public)"
    ok "public_html symlinked to microweber/public"
else
    fail "public_html is not a symlink"
fi

own="$(stat -c '%U' "$MW_DIR")"
[[ "$own" == "$UNIX_USER" ]] || fail "install owner is $own, expected $UNIX_USER"
ok "install owned by $UNIX_USER"

# ---------------------------------------------------------------
# 5. Invoke the scan helper and confirm the new install is visible
# ---------------------------------------------------------------
step "Scan helper picks up the new install"
scan_out="$("$MODULE_DIR/scripts/scan-installations.sh" 2>/dev/null || true)"
if echo "$scan_out" | grep -q "\"install_path\":\"$MW_DIR\""; then
    ok "scan emits row for $MW_DIR"
else
    fail "scan did not report $MW_DIR; output was: $scan_out"
fi

# ---------------------------------------------------------------
# 6. Delete the domain and verify cleanup
# ---------------------------------------------------------------
step "Deleting domain and verifying cleanup"
virtualmin delete-domain --domain "$TEST_DOMAIN" 2>&1 | sed 's/^/  /'

if virtualmin list-domains --name-only | grep -qx "$TEST_DOMAIN"; then
    fail "domain still listed after delete"
fi
[[ ! -d "$MW_DIR" ]] || fail "install dir left behind: $MW_DIR"
[[ ! -d "$HOME_DIR" ]] || fail "home directory left behind: $HOME_DIR"
ok "domain + install fully removed"

# Disarm the cleanup trap — we already deleted it.
trap - EXIT

echo
printf '\033[1;32mAll smoke-test checks passed on %s\033[0m\n' "$(hostname -f)"

#!/usr/bin/env bash
# verify-plugin-registration.sh
# Operator-runnable check that the virtualmin-microweber Webmin
# plugin is correctly INSTALLED into Webmin and REGISTERED with
# Virtualmin. This is the focused subset of test-plugin-on-target.sh
# that does NOT touch any test domain — purely introspection.
#
# It verifies, in order:
#   1. The Webmin module directory exists at the right path
#      (debian: /usr/share/webmin, rhel: /usr/libexec/webmin)
#   2. All required plugin files are present and have the expected
#      shape (module.info parses, lib + feature hooks have valid
#      Perl, scripts are executable).
#   3. /etc/webmin/virtual-server/config has a `plugins=` line that
#      includes `virtualmin-microweber` (this is what makes
#      Virtualmin treat us as a real feature).
#   4. The webmin service is active (best-effort — skipped without
#      systemctl).
#   5. virtualmin list-features (if the CLI is available) reports
#      the feature.
#
# Designed to run on a deployed Virtualmin host. Also runs against a
# staging tree (e.g. inside a container) — pass --webmin-root=/path
# and --skip-systemctl as needed.
#
# Usage:
#   sudo ./scripts/verify-plugin-registration.sh
#   ./scripts/verify-plugin-registration.sh --webmin-root=/usr/share/webmin --skip-systemctl
#
# Exit code 0 on full success, non-zero on first failure.

set -euo pipefail

WEBMIN_ROOT=""
WEBMIN_CONFIG_DIR="/etc/webmin"
SKIP_SYSTEMCTL=0
SKIP_VIRTUALMIN_CLI=0
MODULE_NAME="virtualmin-microweber"

for arg in "$@"; do
    case "$arg" in
        --webmin-root=*)         WEBMIN_ROOT="${arg#*=}" ;;
        --webmin-config-dir=*)   WEBMIN_CONFIG_DIR="${arg#*=}" ;;
        --skip-systemctl)        SKIP_SYSTEMCTL=1 ;;
        --skip-virtualmin-cli)   SKIP_VIRTUALMIN_CLI=1 ;;
        -h|--help)               sed -n '1,30p' "$0"; exit 0 ;;
        *)                       echo "Unknown argument: $arg" >&2; exit 1 ;;
    esac
done

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED" "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE" "$C_RESET" "$*"; }

# ---------------------------------------------------------------
# 1. Locate Webmin root + module directory
# ---------------------------------------------------------------
step "Webmin module installation"

if [[ -z "$WEBMIN_ROOT" ]]; then
    for p in /usr/libexec/webmin /usr/share/webmin; do
        if [[ -d "$p/virtual-server" ]]; then WEBMIN_ROOT="$p"; break; fi
    done
fi

if [[ -z "$WEBMIN_ROOT" || ! -d "$WEBMIN_ROOT" ]]; then
    fail "Webmin root not found (looked for /usr/libexec/webmin and /usr/share/webmin)"
    echo
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi
ok "webmin root: $WEBMIN_ROOT"

MODULE_DIR="$WEBMIN_ROOT/$MODULE_NAME"
if [[ -d "$MODULE_DIR" ]]; then
    ok "module dir: $MODULE_DIR"
else
    fail "module dir missing: $MODULE_DIR"
    echo
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

# ---------------------------------------------------------------
# 2. Required plugin files
# ---------------------------------------------------------------
step "Required plugin files"

REQUIRED_FILES=(
    "module.info"
    "virtualmin-microweber-lib.pl"
    "virtual_feature.pl"
    "config"
    "config.info"
    "index.cgi"
    "lang/en"
    "help/intro.html"
    "scripts/install-microweber.sh"
    "scripts/uninstall-microweber.sh"
    "scripts/scan-installations.sh"
)
for f in "${REQUIRED_FILES[@]}"; do
    if [[ -e "$MODULE_DIR/$f" ]]; then
        ok "$f present"
    else
        fail "$f missing"
    fi
done

# ---------------------------------------------------------------
# 3. module.info parses + has expected keys
# ---------------------------------------------------------------
step "module.info"

if [[ -f "$MODULE_DIR/module.info" ]]; then
    for key in desc longdesc version category depends; do
        if grep -qE "^${key}=" "$MODULE_DIR/module.info"; then
            ok "module.info has ${key}="
        else
            fail "module.info missing ${key}="
        fi
    done

    depends_line=$(grep -E '^depends=' "$MODULE_DIR/module.info" | head -1 | cut -d= -f2-)
    if [[ "$depends_line" == *"virtual-server"* ]]; then
        ok "depends= includes virtual-server"
    else
        fail "depends= does not include virtual-server (got: ${depends_line:-empty})"
    fi
fi

# ---------------------------------------------------------------
# 4. Perl files load — syntax check on the installed copies
# ---------------------------------------------------------------
step "Perl syntax of installed plugin files"

if ! command -v perl >/dev/null 2>&1; then
    fail "perl not installed — cannot syntax-check"
else
    # We need a stub WebminCore for `perl -c` to succeed without the
    # full webmin runtime. Write one to a temp dir and prepend to @INC.
    STUB_DIR=$(mktemp -d /tmp/mw-webmin-stub-XXXXXX)
    cat >"$STUB_DIR/WebminCore.pm" <<'PERL'
package WebminCore;
sub init_config { 1 }
sub import { 1 }
1;
PERL

    for pl in virtualmin-microweber-lib.pl virtual_feature.pl; do
        path="$MODULE_DIR/$pl"
        if [[ ! -f "$path" ]]; then continue; fi
        if perl -I "$STUB_DIR" -c "$path" >/tmp/mw-perl-c.log 2>&1; then
            ok "$pl perl -c clean"
        else
            cat /tmp/mw-perl-c.log | sed 's/^/    /'
            fail "$pl perl -c errors"
        fi
    done

    rm -rf "$STUB_DIR"
    rm -f /tmp/mw-perl-c.log
fi

# ---------------------------------------------------------------
# 5. Shell scripts executable
# ---------------------------------------------------------------
step "Helper scripts executable"
for s in scripts/install-microweber.sh scripts/uninstall-microweber.sh scripts/scan-installations.sh; do
    path="$MODULE_DIR/$s"
    if [[ -x "$path" ]]; then
        ok "$s is executable"
    else
        fail "$s is NOT executable"
    fi
done

# ---------------------------------------------------------------
# 6. Virtualmin's plugins= line includes us
# ---------------------------------------------------------------
step "Virtualmin plugin registration"
VS_CONFIG="$WEBMIN_CONFIG_DIR/virtual-server/config"
if [[ ! -f "$VS_CONFIG" ]]; then
    fail "virtual-server config not found at $VS_CONFIG (Virtualmin not installed?)"
elif grep -qE "^plugins=.*\\b${MODULE_NAME}\\b" "$VS_CONFIG"; then
    ok "${MODULE_NAME} listed in plugins= of $VS_CONFIG"
else
    line=$(grep -E '^plugins=' "$VS_CONFIG" || echo "(no plugins= line)")
    fail "${MODULE_NAME} not in plugins= line: ${line}"
fi

# ---------------------------------------------------------------
# 6b. Webmin ACL grants root access to the module
# ---------------------------------------------------------------
step "Webmin module ACL (root access)"
WEBMIN_ACL="$WEBMIN_CONFIG_DIR/webmin.acl"
if [[ ! -f "$WEBMIN_ACL" ]]; then
    printf '  %s—%s webmin.acl not found at %s — cannot verify module access\n' "$C_BLUE" "$C_RESET" "$WEBMIN_ACL"
elif awk -F: -v m="$MODULE_NAME" \
        '/^root:/{n=split($2,a," ");for(i=1;i<=n;i++)if(a[i]==m){f=1}}END{exit f?0:1}' "$WEBMIN_ACL"; then
    ok "root granted ${MODULE_NAME} in webmin.acl"
else
    fail "root is missing ${MODULE_NAME} in $WEBMIN_ACL — Webmin will 'Access denied' the module (run install.sh or re-install the .wbm.gz to grant it)"
fi

# ---------------------------------------------------------------
# 7. webmin service is active (best effort)
# ---------------------------------------------------------------
if [[ $SKIP_SYSTEMCTL -eq 0 ]] && command -v systemctl >/dev/null 2>&1; then
    step "Webmin service"
    if systemctl is-active --quiet webmin; then
        ok "webmin service is active"
    else
        fail "webmin service is not active"
    fi
fi

# ---------------------------------------------------------------
# 8. Virtualmin CLI sees the feature (best effort)
# ---------------------------------------------------------------
if [[ $SKIP_VIRTUALMIN_CLI -eq 0 ]] && command -v virtualmin >/dev/null 2>&1; then
    step "Virtualmin feature listing"
    if virtualmin list-features 2>/dev/null | grep -q "${MODULE_NAME}"; then
        ok "virtualmin list-features includes ${MODULE_NAME}"
    else
        # Some Virtualmin builds don't list plugin features here;
        # that's not a hard failure, but flag it so the operator can
        # check via the UI.
        printf '  %s!%s virtualmin list-features did not list %s — verify in Webmin UI\n' "$C_YELLOW" "$C_RESET" "$MODULE_NAME"
    fi
fi

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sPlugin is correctly registered with Webmin + Virtualmin.%s\n' "" ""
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

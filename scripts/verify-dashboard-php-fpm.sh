#!/usr/bin/env bash
# verify-dashboard-php-fpm.sh
# Operator-runnable check that the Microweber dashboard PHP-FPM pool
# is configured the way deploy/php-fpm/microweber-dashboard.conf
# describes:
#   - pool config installed in /etc/php/<ver>/fpm/pool.d/
#   - pool runs as root (user = root, group = root)
#   - listen socket = /run/php/microweber-fpm.sock
#   - socket owner = www-data, mode 0660
#   - php-fpm service is active
#   - the socket actually responds to a FastCGI ping (best effort)
#
# Designed to run on a deployed Virtualmin host (root + php-fpm
# installed by scripts/install-microweber-manager.sh). Most checks
# also work in a stripped-down container — only the systemd service
# check is skipped when systemctl isn't present.
#
# Usage:
#   sudo ./scripts/verify-dashboard-php-fpm.sh
#   ./scripts/verify-dashboard-php-fpm.sh --pool-conf=/path/to/pool.conf \
#                                         --socket=/run/php/microweber-fpm.sock
#
# Exit code 0 on full success, non-zero on first failure so it can be
# chained from CI / the install script.

set -euo pipefail

POOL_CONF=""
SOCKET="/run/php/microweber-fpm.sock"
EXPECTED_USER="root"
EXPECTED_GROUP="root"
EXPECTED_SOCKET_OWNER="www-data"
EXPECTED_SOCKET_MODE="660"
SKIP_SERVICE_CHECK=0

for arg in "$@"; do
    case "$arg" in
        --pool-conf=*)        POOL_CONF="${arg#*=}" ;;
        --socket=*)           SOCKET="${arg#*=}" ;;
        --user=*)             EXPECTED_USER="${arg#*=}" ;;
        --group=*)            EXPECTED_GROUP="${arg#*=}" ;;
        --socket-owner=*)     EXPECTED_SOCKET_OWNER="${arg#*=}" ;;
        --socket-mode=*)      EXPECTED_SOCKET_MODE="${arg#*=}" ;;
        --skip-service-check) SKIP_SERVICE_CHECK=1 ;;
        -h|--help)            sed -n '1,25p' "$0"; exit 0 ;;
        *)                    echo "Unknown argument: $arg" >&2; exit 1 ;;
    esac
done

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED" "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE" "$C_RESET" "$*"; }

# ---------------------------------------------------------------
# 0. Locate pool config if not given
# ---------------------------------------------------------------
if [[ -z "$POOL_CONF" ]]; then
    for candidate in \
        /etc/php/8.3/fpm/pool.d/microweber-dashboard.conf \
        /etc/php/8.4/fpm/pool.d/microweber-dashboard.conf \
        /etc/php-fpm.d/microweber-dashboard.conf \
        /usr/local/etc/php-fpm.d/microweber-dashboard.conf
    do
        if [[ -f "$candidate" ]]; then POOL_CONF="$candidate"; break; fi
    done
fi

step "Pool config file"
if [[ -n "$POOL_CONF" && -f "$POOL_CONF" ]]; then
    ok "pool config: $POOL_CONF"
else
    fail "pool config not found (searched debian + rhel paths). Pass --pool-conf=/path"
    echo
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

# ---------------------------------------------------------------
# 1. Pool config sanity — section header + key directives
# ---------------------------------------------------------------
step "Pool config directives"

# Strip comments/leading-whitespace before grep so commented-out
# lines don't satisfy the check.
strip_conf() {
    sed -E -e 's/[[:space:]]*;.*$//' -e 's/^[[:space:]]+//' "$POOL_CONF"
}

if strip_conf | grep -qx '\[microweber-dashboard\]'; then
    ok "[microweber-dashboard] section present"
else
    fail "[microweber-dashboard] section missing"
fi

check_kv() {
    # check_kv <key> <expected> <label>
    local key="$1" expected="$2" label="$3"
    local actual
    actual=$(strip_conf | awk -F= -v k="$key" '
        $1 ~ "^"k"[[:space:]]*$" { gsub(/^[[:space:]]+|[[:space:]]+$/, "", $2); print $2; exit }
    ')
    if [[ "$actual" == "$expected" ]]; then
        ok "${label}: ${actual}"
    else
        fail "${label}: expected '${expected}', got '${actual:-(missing)}'"
    fi
}

check_kv "user"          "$EXPECTED_USER"          "user"
check_kv "group"         "$EXPECTED_GROUP"         "group"
check_kv "listen"        "$SOCKET"                 "listen"
check_kv "listen.owner"  "$EXPECTED_SOCKET_OWNER"  "listen.owner"
check_kv "listen.group"  "$EXPECTED_SOCKET_OWNER"  "listen.group"
check_kv "listen.mode"   "0${EXPECTED_SOCKET_MODE}" "listen.mode"

# ---------------------------------------------------------------
# 2. PHP-FPM service status (skip if no systemctl, e.g. container)
# ---------------------------------------------------------------
if [[ $SKIP_SERVICE_CHECK -eq 0 ]] && command -v systemctl >/dev/null 2>&1; then
    step "PHP-FPM service"
    fpm_unit=""
    for unit in php8.3-fpm php8.4-fpm php-fpm; do
        # systemctl cat exits 0 only if the unit exists; avoids the
        # SIGPIPE-vs-pipefail false negative `list-unit-files | awk |
        # grep -q` was producing under `set -o pipefail`.
        if systemctl cat "${unit}.service" >/dev/null 2>&1; then
            fpm_unit="$unit"; break
        fi
    done
    if [[ -n "$fpm_unit" ]]; then
        if systemctl is-active --quiet "$fpm_unit"; then
            ok "service ${fpm_unit} is active"
        else
            fail "service ${fpm_unit} is not active"
        fi
    else
        fail "no php-fpm systemd unit found (php8.3-fpm / php8.4-fpm / php-fpm)"
    fi
fi

# ---------------------------------------------------------------
# 3. The socket itself — exists, is a socket, owned by www-data, 0660
# ---------------------------------------------------------------
step "Socket ${SOCKET}"
if [[ -S "$SOCKET" ]]; then
    ok "socket exists and is a UNIX socket"

    actual_owner=$(stat -c '%U' "$SOCKET" 2>/dev/null || stat -f '%Su' "$SOCKET" 2>/dev/null || echo "?")
    actual_group=$(stat -c '%G' "$SOCKET" 2>/dev/null || stat -f '%Sg' "$SOCKET" 2>/dev/null || echo "?")
    actual_mode=$(stat -c '%a' "$SOCKET" 2>/dev/null || stat -f '%Lp' "$SOCKET" 2>/dev/null || echo "?")

    if [[ "$actual_owner" == "$EXPECTED_SOCKET_OWNER" ]]; then
        ok "socket owner: ${actual_owner}"
    else
        fail "socket owner: expected '${EXPECTED_SOCKET_OWNER}', got '${actual_owner}'"
    fi

    if [[ "$actual_group" == "$EXPECTED_SOCKET_OWNER" ]]; then
        ok "socket group: ${actual_group}"
    else
        fail "socket group: expected '${EXPECTED_SOCKET_OWNER}', got '${actual_group}'"
    fi

    if [[ "$actual_mode" == "$EXPECTED_SOCKET_MODE" ]]; then
        ok "socket mode: ${actual_mode}"
    else
        fail "socket mode: expected '${EXPECTED_SOCKET_MODE}', got '${actual_mode}'"
    fi
else
    fail "socket does not exist or is not a UNIX socket"
fi

# ---------------------------------------------------------------
# 4. Workers actually run as root (best effort — needs ps)
# ---------------------------------------------------------------
if command -v pgrep >/dev/null 2>&1; then
    step "Worker process user"
    # pgrep -a prints "PID command", pgrep -u filters by user.
    if pgrep -af 'php-fpm.*microweber-dashboard' >/dev/null 2>&1; then
        bad=$(pgrep -af 'php-fpm.*microweber-dashboard' | awk '{print $1}' \
              | xargs -r ps -o user= -p 2>/dev/null \
              | awk -v u="$EXPECTED_USER" '$1 != u {print; c++} END {exit (c?1:0)}') || true
        if [[ -z "${bad:-}" ]]; then
            ok "all microweber-dashboard workers run as ${EXPECTED_USER}"
        else
            fail "worker(s) NOT running as ${EXPECTED_USER}: ${bad}"
        fi
    else
        # Workers may not have spawned yet (no traffic) or may not be
        # named distinctively on RHEL. Don't fail hard, just note.
        ok "no named microweber-dashboard workers visible (will spawn on first request)"
    fi
fi

# ---------------------------------------------------------------
# 5. FastCGI ping over the socket (best effort)
# ---------------------------------------------------------------
if [[ -S "$SOCKET" ]] && command -v cgi-fcgi >/dev/null 2>&1; then
    step "FastCGI ping"
    # Pool's ping.path is unset by default → use /status with HTTP/1.0
    # style env vars. cgi-fcgi -bind -connect <socket> reads stdin as
    # the FastCGI request, but we just want to confirm the socket
    # talks FastCGI; an empty request will draw a Status: 400 / 404
    # which is still a success signal (not a connection refusal).
    if SCRIPT_NAME=/ping SCRIPT_FILENAME=/ping REQUEST_METHOD=GET QUERY_STRING= \
            cgi-fcgi -bind -connect "$SOCKET" </dev/null \
            >/tmp/verify-php-fpm-ping.log 2>&1; then
        ok "FastCGI socket responded"
    else
        # Connection refused / EPIPE = real failure. A Status: line
        # in the output = the socket responded, even with an error.
        if grep -q "Status:" /tmp/verify-php-fpm-ping.log; then
            ok "FastCGI socket responded (status line returned)"
        else
            tail -10 /tmp/verify-php-fpm-ping.log | sed 's/^/    /'
            fail "FastCGI ping failed"
        fi
    fi
    rm -f /tmp/verify-php-fpm-ping.log
fi

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sAll PHP-FPM pool checks passed.%s\n' "" ""
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

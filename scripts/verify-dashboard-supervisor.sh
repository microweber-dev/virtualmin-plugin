#!/usr/bin/env bash
# verify-dashboard-supervisor.sh
# Operator-runnable check that the Microweber dashboard's Supervisor
# config is loaded and that every program in the [group:microweber]
# is in RUNNING state.
#
# Validates what scripts/install-microweber-manager.sh wires up:
#   - /etc/supervisor/conf.d/microweber-dashboard.conf is present
#   - supervisord knows about both programs (mw-queue-worker x2,
#     mw-scheduler x1)
#   - `supervisorctl status microweber:*` reports every process as
#     RUNNING
#   - each running process is owned by `root`
#
# Designed for a deployed Virtualmin host (root + supervisor running
# under systemd). Also works in a stripped-down container — pass
# --conf=/path and --supervisor-conf=/path if your distro uses a
# different layout.
#
# Usage:
#   sudo ./scripts/verify-dashboard-supervisor.sh
#   ./scripts/verify-dashboard-supervisor.sh --conf=/etc/supervisor/conf.d/microweber-dashboard.conf
#
# Exit code 0 on full success, non-zero on first failure.

set -euo pipefail

CONF=""
SUPERVISOR_CONF=""
EXPECTED_USER="root"
EXPECTED_GROUP="microweber"
EXPECTED_PROGRAMS=("mw-queue-worker" "mw-scheduler")
EXPECTED_QUEUE_WORKERS=2

for arg in "$@"; do
    case "$arg" in
        --conf=*)            CONF="${arg#*=}" ;;
        --supervisor-conf=*) SUPERVISOR_CONF="${arg#*=}" ;;
        --user=*)            EXPECTED_USER="${arg#*=}" ;;
        -h|--help)           sed -n '1,22p' "$0"; exit 0 ;;
        *)                   echo "Unknown argument: $arg" >&2; exit 1 ;;
    esac
done

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED" "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE" "$C_RESET" "$*"; }

# ---------------------------------------------------------------
# 0. Locate the conf file we deploy
# ---------------------------------------------------------------
if [[ -z "$CONF" ]]; then
    for candidate in \
        /etc/supervisor/conf.d/microweber-dashboard.conf \
        /etc/supervisord.d/microweber-dashboard.conf \
        /etc/supervisord.d/microweber-dashboard.ini
    do
        if [[ -f "$candidate" ]]; then CONF="$candidate"; break; fi
    done
fi

step "Supervisor program config"
if [[ -n "$CONF" && -f "$CONF" ]]; then
    ok "config: $CONF"
else
    fail "microweber-dashboard supervisor conf not found. Pass --conf=/path"
    echo
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

# ---------------------------------------------------------------
# 1. Conf sanity — programs + group present, user=root, autorestart
# ---------------------------------------------------------------
step "Conf directives"

# Strip ini-style comments (";" or "#" leading) before grepping.
strip_conf() {
    sed -E -e 's/[[:space:]]*;.*$//' -e 's/[[:space:]]*#.*$//' -e 's/^[[:space:]]+//' "$CONF"
}

stripped=$(strip_conf)

for prog in "${EXPECTED_PROGRAMS[@]}"; do
    if printf '%s\n' "$stripped" | grep -qx "\[program:${prog}\]"; then
        ok "[program:${prog}] section present"
    else
        fail "[program:${prog}] section missing"
    fi
done

if printf '%s\n' "$stripped" | grep -qx "\[group:${EXPECTED_GROUP}\]"; then
    ok "[group:${EXPECTED_GROUP}] section present"
else
    fail "[group:${EXPECTED_GROUP}] section missing"
fi

# user= directives — both program sections should specify root.
user_lines=$(printf '%s\n' "$stripped" | grep -c "^user=${EXPECTED_USER}$" || true)
if [[ "$user_lines" -ge "${#EXPECTED_PROGRAMS[@]}" ]]; then
    ok "user=${EXPECTED_USER} on all program sections (${user_lines} entries)"
else
    fail "user=${EXPECTED_USER} appears ${user_lines}× — expected at least ${#EXPECTED_PROGRAMS[@]}"
fi

if printf '%s\n' "$stripped" | grep -qx "numprocs=${EXPECTED_QUEUE_WORKERS}"; then
    ok "queue worker numprocs=${EXPECTED_QUEUE_WORKERS}"
else
    fail "expected numprocs=${EXPECTED_QUEUE_WORKERS} on mw-queue-worker"
fi

if printf '%s\n' "$stripped" | grep -q "^autorestart=true"; then
    ok "autorestart=true present"
else
    fail "autorestart=true missing on at least one program"
fi

# ---------------------------------------------------------------
# 2. supervisord knows the programs (reread → no diff = synced)
# ---------------------------------------------------------------
if ! command -v supervisorctl >/dev/null 2>&1; then
    fail "supervisorctl not installed — cannot probe live state"
    echo
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

step "supervisorctl status microweber:*"
if ! supervisorctl status microweber:* >/tmp/verify-supervisor-status.log 2>&1; then
    # Empty group / not loaded = real failure; print and bail.
    cat /tmp/verify-supervisor-status.log | sed 's/^/    /'
fi

if ! [[ -s /tmp/verify-supervisor-status.log ]]; then
    fail "supervisorctl returned no status lines for microweber:*"
else
    # Each line: "microweber:mw-queue-worker_00  RUNNING   pid 1234, uptime 0:01:02"
    total=$(wc -l </tmp/verify-supervisor-status.log)
    running=$(grep -c '\bRUNNING\b' /tmp/verify-supervisor-status.log || true)
    not_running=$(grep -vE '\bRUNNING\b' /tmp/verify-supervisor-status.log || true)

    if [[ "$total" -ge $((EXPECTED_QUEUE_WORKERS + 1)) ]]; then
        ok "supervisor reports ${total} processes in microweber group"
    else
        fail "expected at least $((EXPECTED_QUEUE_WORKERS + 1)) processes, got ${total}"
    fi

    if [[ "$running" -eq "$total" ]]; then
        ok "all ${running} processes RUNNING"
    else
        fail "${running}/${total} processes RUNNING"
        printf '%s\n' "$not_running" | sed 's/^/    /'
    fi

    # Per-process worker name verification — make sure both queue
    # workers are present (numprocs=2 spawns _00 and _01).
    for n in 00 01; do
        if grep -q "mw-queue-worker_${n}" /tmp/verify-supervisor-status.log; then
            ok "worker mw-queue-worker_${n} present"
        else
            fail "worker mw-queue-worker_${n} missing"
        fi
    done
    if grep -q "mw-scheduler" /tmp/verify-supervisor-status.log; then
        ok "scheduler mw-scheduler present"
    else
        fail "scheduler mw-scheduler missing"
    fi
fi

# ---------------------------------------------------------------
# 3. Each running pid actually belongs to ${EXPECTED_USER}
# ---------------------------------------------------------------
if [[ -s /tmp/verify-supervisor-status.log ]] && command -v ps >/dev/null 2>&1; then
    step "Process owner"
    pids=$(grep -oE 'pid [0-9]+' /tmp/verify-supervisor-status.log | awk '{print $2}')
    bad=""
    for pid in $pids; do
        u=$(ps -o user= -p "$pid" 2>/dev/null | awk '{$1=$1; print}')
        if [[ -n "$u" && "$u" != "$EXPECTED_USER" ]]; then
            bad="${bad}${pid}=${u} "
        fi
    done
    if [[ -z "$bad" ]]; then
        ok "all pids run as ${EXPECTED_USER}"
    else
        fail "wrong owner: ${bad}"
    fi
fi
rm -f /tmp/verify-supervisor-status.log

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sAll Supervisor checks passed.%s\n' "" ""
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

#!/usr/bin/env bash
# verify-dashboard-scheduler.sh
# Operator-runnable check that the Microweber dashboard's scheduler
# (managed by Supervisor — see deploy/supervisor/...) is firing
# scheduled tasks.
#
# How it works:
#   1. Confirm `microweber:mw-scheduler` is RUNNING in supervisor.
#   2. Confirm `php artisan schedule:list` is reachable (proves the
#      Laravel scheduler subsystem boots).
#   3. Confirm `php artisan schedule:run --no-interaction` exits 0
#      — that's the very command the supervisor's bash loop runs
#      every 60s.
#   4. End-to-end tick test: append a one-shot `Schedule::call()`
#      task to routes/console.php that touches a marker file
#      everyMinute(), then wait up to --timeout seconds for the
#      supervisor scheduler's next tick to fire it. The original
#      routes/console.php is restored on EXIT.
#
# Designed for a deployed Virtualmin host (root + supervisor running
# the scheduler against the deployed app at MW_APP_DIR). Also works
# against a dev checkout — pass --app-dir=/path.
#
# Usage:
#   sudo ./scripts/verify-dashboard-scheduler.sh
#   ./scripts/verify-dashboard-scheduler.sh --app-dir=/path --timeout=90
#
# Exit code 0 on full success, non-zero on first failure.

set -euo pipefail

APP_DIR="${MW_APP_DIR:-/usr/share/microweber/virtualmin-plugin}"
TIMEOUT=90
SCHEDULER_NAME="microweber:mw-scheduler"
SKIP_SUPERVISOR=0
SKIP_TICK_TEST=0

for arg in "$@"; do
    case "$arg" in
        --app-dir=*)        APP_DIR="${arg#*=}" ;;
        --timeout=*)        TIMEOUT="${arg#*=}" ;;
        --scheduler=*)      SCHEDULER_NAME="${arg#*=}" ;;
        --skip-supervisor)  SKIP_SUPERVISOR=1 ;;
        --skip-tick-test)   SKIP_TICK_TEST=1 ;;
        -h|--help)          sed -n '1,28p' "$0"; exit 0 ;;
        *)                  echo "Unknown argument: $arg" >&2; exit 1 ;;
    esac
done

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED" "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE" "$C_RESET" "$*"; }

MARKER="/tmp/mw-scheduler-marker-$$"
CONSOLE_FILE="${APP_DIR}/routes/console.php"
CONSOLE_BAK=""

cleanup() {
    rm -f "$MARKER"
    if [[ -n "$CONSOLE_BAK" && -f "$CONSOLE_BAK" ]]; then
        mv -f "$CONSOLE_BAK" "$CONSOLE_FILE"
    fi
}
trap cleanup EXIT

# ---------------------------------------------------------------
# 1. Supervisor scheduler is RUNNING
# ---------------------------------------------------------------
if [[ $SKIP_SUPERVISOR -eq 0 ]]; then
    step "Supervisor scheduler"
    if ! command -v supervisorctl >/dev/null 2>&1; then
        fail "supervisorctl not installed"
    else
        status_line=$(supervisorctl status "$SCHEDULER_NAME" 2>&1 || true)
        if printf '%s\n' "$status_line" | grep -q '\bRUNNING\b'; then
            ok "${SCHEDULER_NAME} is RUNNING"
        else
            printf '%s\n' "$status_line" | sed 's/^/    /'
            fail "${SCHEDULER_NAME} is not RUNNING"
        fi
    fi
fi

# ---------------------------------------------------------------
# 2. App + artisan present
# ---------------------------------------------------------------
step "Laravel app at ${APP_DIR}"
if [[ ! -f "$APP_DIR/artisan" ]]; then
    fail "no artisan at ${APP_DIR}/artisan"
    echo
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi
ok "found artisan"

# ---------------------------------------------------------------
# 3. schedule:list reachable
# ---------------------------------------------------------------
step "Schedule subsystem"
if (cd "$APP_DIR" && php artisan schedule:list --no-interaction) >/tmp/verify-sched-list.log 2>&1; then
    ok "artisan schedule:list exits 0"
else
    cat /tmp/verify-sched-list.log | sed 's/^/    /'
    fail "artisan schedule:list failed"
fi
rm -f /tmp/verify-sched-list.log

# ---------------------------------------------------------------
# 4. schedule:run can be invoked (this is what the supervisor loop
#    runs every 60s)
# ---------------------------------------------------------------
step "Direct schedule:run"
if (cd "$APP_DIR" && php artisan schedule:run --no-interaction) >/tmp/verify-sched-run.log 2>&1; then
    ok "artisan schedule:run exits 0"
else
    cat /tmp/verify-sched-run.log | sed 's/^/    /'
    fail "artisan schedule:run failed"
fi
rm -f /tmp/verify-sched-run.log

# ---------------------------------------------------------------
# 5. End-to-end tick test — append a one-shot Schedule::call task
#    and wait for the supervisor scheduler to fire it.
# ---------------------------------------------------------------
if [[ $SKIP_TICK_TEST -eq 0 ]]; then
    step "End-to-end scheduler tick"

    if [[ ! -f "$CONSOLE_FILE" ]]; then
        fail "routes/console.php missing — cannot inject marker task"
    else
        CONSOLE_BAK="${CONSOLE_FILE}.verify-bak.$$"
        cp -f "$CONSOLE_FILE" "$CONSOLE_BAK"

        # Append a Schedule::call() that touches the marker every minute.
        # The everyMinute() cron expression matches all minutes, so the
        # next supervisor tick will execute it.
        cat >>"$CONSOLE_FILE" <<MARK

// === verify-dashboard-scheduler.sh marker — auto-removed on script exit
\Illuminate\Support\Facades\Schedule::call(function () {
    file_put_contents('${MARKER}', date('c'));
})->everyMinute()->name('mw-verify-marker-${$}')->withoutOverlapping();
MARK

        ok "injected marker task into routes/console.php"

        rm -f "$MARKER"
        elapsed=0
        while [[ $elapsed -lt $TIMEOUT ]]; do
            if [[ -f "$MARKER" ]]; then break; fi
            sleep 2
            elapsed=$((elapsed + 2))
        done

        if [[ -f "$MARKER" ]]; then
            ok "marker file appeared after ${elapsed}s (scheduler fired the task)"
            ok "marker payload: $(cat "$MARKER")"
        else
            fail "marker did NOT appear within ${TIMEOUT}s — scheduler not firing"
            # Surface what supervisor sees for the scheduler
            if command -v supervisorctl >/dev/null 2>&1; then
                supervisorctl status "$SCHEDULER_NAME" 2>&1 | sed 's/^/    /'
            fi
        fi
    fi
fi

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sScheduler is firing tasks.%s\n' "" ""
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

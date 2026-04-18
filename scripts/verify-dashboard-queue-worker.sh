#!/usr/bin/env bash
# verify-dashboard-queue-worker.sh
# Operator-runnable check that the Microweber dashboard's queue
# worker (managed by Supervisor — see deploy/supervisor/...) is
# actually consuming jobs from the database queue.
#
# How it works:
#   1. Confirm supervisorctl reports mw-queue-worker_00 RUNNING.
#   2. Confirm the deployed Laravel app exists and the `jobs` table
#      is reachable (queue:table migration applied).
#   3. Dispatch a closure job that touches a marker file on disk.
#      Laravel wraps anonymous closures in CallQueuedClosure and
#      serialises them onto whatever queue connection is configured
#      (database, by default).
#   4. Poll for the marker file. If it appears within --timeout
#      seconds, the worker successfully picked up and executed the
#      job. Otherwise the queue is broken.
#   5. Confirm the `jobs` table is back to zero pending rows for
#      that test (so we don't leave junk behind).
#
# Designed for a deployed Virtualmin host (root + supervisor running
# the queue worker against the deployed app at MW_APP_DIR). Also
# works against a dev checkout — pass --app-dir=/path/to/app.
#
# Usage:
#   sudo ./scripts/verify-dashboard-queue-worker.sh
#   ./scripts/verify-dashboard-queue-worker.sh --app-dir=/path --timeout=30
#
# Exit code 0 on full success, non-zero on first failure.

set -euo pipefail

APP_DIR="${MW_APP_DIR:-/usr/share/microweber/virtualmin-plugin}"
TIMEOUT=30
WORKER_NAME="microweber:mw-queue-worker_00"
SKIP_SUPERVISOR=0

for arg in "$@"; do
    case "$arg" in
        --app-dir=*)        APP_DIR="${arg#*=}" ;;
        --timeout=*)        TIMEOUT="${arg#*=}" ;;
        --worker=*)         WORKER_NAME="${arg#*=}" ;;
        --skip-supervisor)  SKIP_SUPERVISOR=1 ;;
        -h|--help)          sed -n '1,30p' "$0"; exit 0 ;;
        *)                  echo "Unknown argument: $arg" >&2; exit 1 ;;
    esac
done

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED" "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE" "$C_RESET" "$*"; }

MARKER="/tmp/mw-queue-worker-marker-$$"
DISPATCHER=""
cleanup() { rm -f "$MARKER" "${DISPATCHER:-}"; }
trap cleanup EXIT

# ---------------------------------------------------------------
# 1. Supervisor worker is RUNNING (skip if you're running queue:work
#    by hand — e.g. inside a container without supervisor)
# ---------------------------------------------------------------
if [[ $SKIP_SUPERVISOR -eq 0 ]]; then
    step "Supervisor worker"
    if ! command -v supervisorctl >/dev/null 2>&1; then
        fail "supervisorctl not installed"
    else
        status_line=$(supervisorctl status "$WORKER_NAME" 2>&1 || true)
        if printf '%s\n' "$status_line" | grep -q '\bRUNNING\b'; then
            ok "${WORKER_NAME} is RUNNING"
        else
            printf '%s\n' "$status_line" | sed 's/^/    /'
            fail "${WORKER_NAME} is not RUNNING"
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

# Helper: write a tiny PHP bootstrapper to a real file and execute
# it. We can't use `php artisan tinker --execute=` for closure
# dispatch because Laravel's SerializableClosure uses reflection on
# the closure's source file; tinker's eval() leaves no source path.
DISPATCHER=$(mktemp --suffix=.php /tmp/mw-queue-dispatch-XXXXXX)

cat >"$DISPATCHER" <<PHP
<?php
require '${APP_DIR}/vendor/autoload.php';
\$app = require '${APP_DIR}/bootstrap/app.php';
\$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();

\$marker = '${MARKER}';
dispatch(function () use (\$marker) {
    file_put_contents(\$marker, date('c'));
});
echo DB::table('jobs')->count(), "\n";
PHP

# ---------------------------------------------------------------
# 3. jobs table is reachable
# ---------------------------------------------------------------
step "Queue backing store"
pending_before=$(php -r "
require '${APP_DIR}/vendor/autoload.php';
\$app = require '${APP_DIR}/bootstrap/app.php';
\$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
echo DB::table('jobs')->count();
" 2>/dev/null || true)
if [[ "$pending_before" =~ ^[0-9]+$ ]]; then
    ok "jobs table reachable (${pending_before} pending before test)"
else
    fail "could not read jobs table — migrate first?"
    echo
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

# ---------------------------------------------------------------
# 4. Dispatch a marker closure job, poll for the marker file
# ---------------------------------------------------------------
step "Dispatch + execute marker job"
rm -f "$MARKER"
if ! php "$DISPATCHER" >/tmp/verify-queue-dispatch.log 2>&1; then
    cat /tmp/verify-queue-dispatch.log | sed 's/^/    /'
    rm -f /tmp/verify-queue-dispatch.log
    fail "dispatch failed"
    echo
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi
rm -f /tmp/verify-queue-dispatch.log
ok "marker job dispatched"

elapsed=0
while [[ $elapsed -lt $TIMEOUT ]]; do
    if [[ -f "$MARKER" ]]; then break; fi
    sleep 1
    elapsed=$((elapsed + 1))
done

if [[ -f "$MARKER" ]]; then
    ok "marker file appeared after ${elapsed}s (worker executed the job)"
    payload=$(cat "$MARKER")
    ok "marker payload: ${payload}"
else
    fail "marker did NOT appear within ${TIMEOUT}s — worker not consuming jobs"
fi

# ---------------------------------------------------------------
# 5. Queue cleared back to baseline
# ---------------------------------------------------------------
step "Queue drained"
pending_after=$(cd "$APP_DIR" && php artisan tinker --execute='echo \DB::table("jobs")->count();' 2>/dev/null | tail -1 | tr -d '[:space:]' || true)
if [[ "$pending_after" =~ ^[0-9]+$ ]]; then
    if [[ "$pending_after" -le "$pending_before" ]]; then
        ok "jobs table back to ${pending_after} pending (baseline ${pending_before})"
    else
        fail "queue still has $((pending_after - pending_before)) extra job(s) pending — worker may be stuck"
    fi
else
    fail "could not re-check jobs table"
fi

# Surface failed_jobs as a warning, not a hard failure (older test
# residue can live there).
failed_count=$(cd "$APP_DIR" && php artisan tinker --execute='echo \DB::table("failed_jobs")->count();' 2>/dev/null | tail -1 | tr -d '[:space:]' || true)
if [[ "$failed_count" =~ ^[0-9]+$ ]] && [[ "$failed_count" -gt 0 ]]; then
    printf '  %s!%s failed_jobs table has %s row(s) — investigate with `artisan queue:failed`\n' "$C_YELLOW" "$C_RESET" "$failed_count"
fi

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sQueue worker is processing jobs.%s\n' "" ""
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

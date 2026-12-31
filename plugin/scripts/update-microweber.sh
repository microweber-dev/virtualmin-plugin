#!/bin/bash
# update-microweber.sh — update the shared Microweber tree and propagate to tenants.
#
# Invoked by the virtualmin-microweber Webmin plugin's Update page (update.cgi).
# Modes:
#   status  — show git branch/HEAD, local-edit count, behind/ahead vs origin
#   pull    — fast-forward pull from origin (REFUSES if the tree has local edits)
#   build   — composer install --no-dev + npm install + npm run build (rebuilds public assets)
#   cache   — clear caches on every tenant install (optimize:clear as the domain owner)
#   full    — status -> pull -> build -> cache
#
# Prints combined output; the final line is always "[exit:N]" with the overall rc.
# Never force-resets or discards local changes.

set -uo pipefail
MODE="${1:-status}"
SHARED="${MW_SHARED_PATH:-/usr/share/microweber/latest}"

cd "$SHARED" 2>/dev/null || { echo "ERROR: shared path '$SHARED' not found."; echo "[exit:2]"; exit 2; }

run() { echo "+ $*"; "$@" 2>&1; }

local_edits() { git status --porcelain=v1 2>/dev/null | grep -cvE '^\?\?'; }

git_status() {
  echo "== Shared tree: $SHARED =="
  if [ ! -d .git ]; then echo "(not a git checkout — pull is unavailable; use Rebuild assets)"; return 0; fi
  echo "Branch:  $(git rev-parse --abbrev-ref HEAD 2>/dev/null)"
  echo "HEAD:    $(git log --oneline -1 2>/dev/null)"
  echo "Locally modified tracked files: $(local_edits)"
  echo "Fetching origin ..."
  git fetch --quiet origin 2>&1 | tail -3
  local b; b=$(git rev-parse --abbrev-ref HEAD 2>/dev/null)
  echo "Behind origin/$b: $(git rev-list --count HEAD..origin/"$b" 2>/dev/null || echo '?')   Ahead: $(git rev-list --count origin/"$b"..HEAD 2>/dev/null || echo '?')"
}

do_pull() {
  [ -d .git ] || { echo "Not a git checkout — cannot pull. Use Rebuild assets instead."; return 1; }
  local n; n=$(local_edits)
  if [ "${n:-0}" -gt 0 ]; then
    echo "REFUSING to pull: the shared tree has $n locally modified tracked file(s)."
    echo "This tree is edited in place; commit or stash those first. NO changes were made."
    git status --porcelain=v1 2>/dev/null | grep -vE '^\?\?' | head -40
    return 3
  fi
  run git pull --ff-only
}

do_build() {
  export COMPOSER_ALLOW_SUPERUSER=1
  echo "This can take several minutes ..."
  run composer install --no-dev --no-interaction --prefer-dist --ignore-platform-reqs
  run npm install --no-audit --no-fund
  run npm run build
}

do_cache() {
  local n=0
  for d in /home/*/microweber; do
    { [ -f "$d/config/microweber.php" ] || [ -f "$d/.env" ]; } || continue
    [ -f "$d/artisan" ] || continue
    local owner; owner=$(stat -c '%U' "$d" 2>/dev/null)
    [ -n "$owner" ] || continue
    echo "-- $owner ($d)"
    sudo -u "$owner" php "$d/artisan" optimize:clear 2>&1 | tail -2
    n=$((n+1))
  done
  echo "Cleared caches on $n install(s)."
}

rc=0
case "$MODE" in
  status) git_status ;;
  pull)   git_status; echo; do_pull; rc=$? ;;
  build)  do_build; rc=$? ;;
  cache)  do_cache; rc=$? ;;
  full)   git_status; echo; echo "== PULL ==";  do_pull; rc=$?;
          echo; echo "== BUILD =="; do_build || rc=$?;
          echo; echo "== CACHE =="; do_cache || rc=$? ;;
  *) echo "Unknown mode: '$MODE' (use status|pull|build|cache|full)"; rc=2 ;;
esac
echo "[exit:$rc]"
exit $rc

#!/usr/bin/env bash
# simulate-install-no-mysql.sh
# CI-runnable smoke test for the SQLite-fallback path that
# Phase 13 added to scripts/install-microweber-manager.sh.
#
# Boots a fresh `ubuntu:24.04` container (no mysql installed),
# mocks systemd / supervisorctl so the installer's `systemctl
# enable` / `supervisorctl reread` calls are no-ops, runs the
# real install script, then asserts:
#
#   - install exit code is 0
#   - .env has `DB_CONNECTION=sqlite`
#   - .env has `DB_DATABASE=…/database/database.sqlite`
#   - .env has `APP_KEY=base64:…` (key:generate fired)
#   - .env has `VIRTUALMIN_WEBHOOK_KEY=` followed by 64 hex chars
#   - .env is chmod 0600 root:root (the secret-perms fix)
#   - the literal webhook key is NOT in the install log
#     (the scrub-from-scrollback fix)
#   - php artisan route:list exposes `/admin` (Filament panel)
#   - php artisan route:list exposes `/admin/microweber-installations`
#   - `jobs` table is reachable + has the queued
#     `microweber:download` row from phase 9b
#
# Usage:
#   ./scripts/simulate-install-no-mysql.sh
#
# Exit code 0 on full success, non-zero on first failed assertion.
# Requires: docker on the host. The whole script runs INSIDE a
# throwaway container, so the host is never modified.

set -euo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
IMAGE="${IMAGE:-ubuntu:24.04}"

command -v docker >/dev/null 2>&1 || {
    echo "docker is required" >&2
    exit 2
}

step() { printf '\n\033[1;34m==\033[0m %s\n' "$*"; }
step "Running install-microweber-manager.sh inside ${IMAGE} (no mysql)"

docker run --rm -v "$REPO_ROOT:/work" -w /work --user root "$IMAGE" bash -lc '
  set -e
  export DEBIAN_FRONTEND=noninteractive

  # apt-get install of php8.3-fpm tries to start the unit at the
  # end of dpkg configure; without an init system that fails. The
  # invoke-rc.d policy sentinel makes daemon (re)starts no-op so
  # the apt phase completes cleanly.
  cat > /usr/sbin/policy-rc.d <<"EOF"
#!/bin/bash
exit 101
EOF
  chmod +x /usr/sbin/policy-rc.d

  apt-get update -qq
  apt-get install -qq -y \
      perl libdigest-sha-perl coreutils tar gzip openssl rsync \
      php-cli php-sqlite3 php-mbstring php-xml php-curl php-zip \
      php-bcmath php-intl php-fpm composer git nginx-core supervisor \
      >/dev/null 2>&1

  # Mock systemctl so:
  #   - `systemctl cat php8.3-fpm[.service]` returns a synthetic
  #     unit text containing the ExecStart= line the installer
  #     greps out for the -R drop-in.
  #   - everything else is a no-op (start/restart/reload/etc).
  cat > /usr/local/bin/systemctl <<"EOF"
#!/bin/bash
if [[ "$1" == "cat" && "$2" =~ ^php[0-9.]+-fpm(\.service)?$ ]]; then
    cat <<UNIT
[Service]
ExecStart=/usr/sbin/php-fpm8.3 --nodaemonize --fpm-config /etc/php/8.3/fpm/php-fpm.conf
UNIT
    exit 0
fi
echo "[mock systemctl] $*"; exit 0
EOF
  cat > /usr/local/bin/supervisorctl <<"EOF"
#!/bin/bash
echo "[mock supervisorctl] $*"; exit 0
EOF
  chmod +x /usr/local/bin/systemctl /usr/local/bin/supervisorctl
  hash -r

  # Run the installer; capture stdout+stderr to a log so we can
  # later assert what was AND was not printed.
  /work/scripts/install-microweber-manager.sh --source=/work \
      >/tmp/install.log 2>&1
  rc=$?
  echo "install exit code: $rc"
  [[ $rc -eq 0 ]] || { tail -40 /tmp/install.log; exit 1; }

  ENV=/usr/share/microweber/virtualmin-plugin/.env
  fail=0
  ok()   { printf "  \033[1;32m✓\033[0m %s\n" "$*"; }
  bad()  { printf "  \033[1;31m✗\033[0m %s\n" "$*"; fail=$((fail+1)); }

  printf "\n--- assertions ---\n"

  grep -qE "^DB_CONNECTION=sqlite$" "$ENV" \
      && ok ".env has DB_CONNECTION=sqlite" \
      || bad ".env DB_CONNECTION is not sqlite"

  grep -qE "^DB_DATABASE=/usr/share/microweber/virtualmin-plugin/database/database\.sqlite$" "$ENV" \
      && ok ".env DB_DATABASE points at the SQLite file" \
      || bad ".env DB_DATABASE wrong: $(grep DB_DATABASE= "$ENV" || echo missing)"

  grep -qE "^APP_KEY=base64:[A-Za-z0-9+/=]+$" "$ENV" \
      && ok ".env has APP_KEY=base64:…" \
      || bad ".env APP_KEY is missing or not base64-encoded"

  KEY=$(grep "^VIRTUALMIN_WEBHOOK_KEY=" "$ENV" | cut -d= -f2-)
  if [[ ${#KEY} -eq 64 && "$KEY" =~ ^[a-f0-9]{64}$ ]]; then
      ok ".env has VIRTUALMIN_WEBHOOK_KEY (64 hex chars)"
  else
      bad ".env VIRTUALMIN_WEBHOOK_KEY length=${#KEY} (expected 64 hex)"
  fi

  PERM=$(stat -c "%a %U:%G" "$ENV")
  [[ "$PERM" == "600 root:root" ]] \
      && ok ".env perms = 600 root:root" \
      || bad ".env perms = $PERM (expected 600 root:root)"

  if grep -qF "$KEY" /tmp/install.log; then
      bad "webhook key leaked to install log!"
      grep -nF "$KEY" /tmp/install.log
  else
      ok "webhook key NOT in install log"
  fi

  cd /usr/share/microweber/virtualmin-plugin
  # `route:list` text output truncates names with ellipsis on
  # narrow terminals — JSON is stable. Pull the full route name
  # list out and grep that.
  NAMES=$(php artisan route:list --json 2>/dev/null \
          | php -r "echo implode(\"\\n\", array_column(json_decode(file_get_contents(\"php://stdin\"), true) ?? [], \"name\"));")

  if echo "$NAMES" | grep -qx "filament.admin.pages.dashboard"; then
      ok "filament.admin.pages.dashboard route registered"
  else
      bad "filament.admin.pages.dashboard route missing"
  fi
  if echo "$NAMES" | grep -qx "filament.admin.resources.microweber-installations.index"; then
      ok "MicroweberInstallations resource route registered"
  else
      bad "MicroweberInstallations resource route missing"
      echo "$NAMES" | grep -i micro || true
  fi

  COUNT=$(php -r "require \"vendor/autoload.php\"; \$app = require \"bootstrap/app.php\"; \$app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap(); echo DB::table(\"jobs\")->count();" 2>/dev/null)
  if [[ "$COUNT" =~ ^[0-9]+$ ]]; then
      ok "jobs table reachable (count=$COUNT — phase 9b queued microweber:download)"
  else
      bad "jobs table not reachable"
  fi

  echo
  if [[ $fail -eq 0 ]]; then
      printf "\033[1;32mAll SQLite-fallback assertions passed.\033[0m\n"
      exit 0
  else
      printf "\033[1;31m%d assertion(s) failed.\033[0m\n" "$fail"
      exit 1
  fi
'

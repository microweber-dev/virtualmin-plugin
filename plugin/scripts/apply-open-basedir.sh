#!/usr/bin/env bash
# apply-open-basedir.sh
# Repair command: apply a PHP open_basedir restriction to every existing
# Microweber domain, confining each site's PHP to "<home>/:<shared>/:/tmp/".
#
# Why: suEXEC already runs each site as its own uid and home dirs are 0750,
# so cross-account reads are blocked — but without open_basedir a tenant's
# PHP can still read world-readable paths outside its home. This adds that
# hard boundary as defense-in-depth. feature_setup (virtual_feature.pl)
# applies the same value on install; this script fixes sites created before
# that landed. Idempotent — safe to re-run.
#
# The home MUST be each domain's own home (never bare /home) or the
# restriction would let a tenant reach sibling homes. The shared tree is
# required because every install symlinks its framework code into it.
#
# Usage:
#   apply-open-basedir.sh [shared_path]
#     shared_path : the shared Microweber tree. Default /usr/share/microweber/latest.
#
# Exit code: 0 if every targeted domain succeeded, 1 if any failed.
set -u

VMIN=/usr/sbin/virtualmin
SHARED="${1:-/usr/share/microweber/latest}"

if [ ! -x "$VMIN" ]; then
    echo "ERROR: $VMIN not found or not executable" >&2
    exit 1
fi

ok=0; skip=0; fail=0

while IFS= read -r dom; do
    [ -n "$dom" ] || continue
    # Resolve this domain's own home directory.
    home=$("$VMIN" list-domains --domain "$dom" --multiline 2>/dev/null \
        | awk -F': ' '/^[[:space:]]*Home directory:/ {print $2; exit}')
    if [ -z "$home" ] || [ ! -d "$home" ]; then
        echo "SKIP $dom (no home)"
        skip=$((skip+1))
        continue
    fi
    # Only touch domains that actually have a Microweber install.
    if [ ! -e "$home/microweber/config/microweber.php" ]; then
        echo "SKIP $dom (not a Microweber install)"
        skip=$((skip+1))
        continue
    fi
    value="$home/:$SHARED/:/tmp/"
    if out=$("$VMIN" modify-php-ini --domain "$dom" \
                --ini-name open_basedir --ini-value "$value" 2>&1); then
        echo "OK   $dom -> $value"
        ok=$((ok+1))
    else
        echo "FAIL $dom: $out"
        fail=$((fail+1))
    fi
done <<EOF
$("$VMIN" list-domains --name-only 2>/dev/null)
EOF

echo "----"
echo "applied=$ok skipped=$skip failed=$fail"
[ "$fail" -eq 0 ]

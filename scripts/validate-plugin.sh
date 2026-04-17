#!/usr/bin/env bash
# validate-plugin.sh
# Static validator for the virtualmin-microweber Webmin plugin.
#
# Runs a battery of offline checks against the source tree under plugin/
# (or a built .wbm.gz if --archive=PATH is given) and fails loudly on any
# regression. Used in CI and before cutting a release.
#
# Exit code is 0 on success, non-zero on first failure.
#
# Usage:
#   scripts/validate-plugin.sh [--archive=PATH]

set -euo pipefail

readonly REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC_DIR="$REPO_ROOT/plugin"
ARCHIVE=""

for arg in "$@"; do
    case "$arg" in
        --archive=*) ARCHIVE="${arg#*=}" ;;
        -h|--help)   sed -n '1,14p' "$0"; exit 0 ;;
        *)           echo "Unknown argument: $arg" >&2; exit 1 ;;
    esac
done

fails=0
ok()   { printf '  \033[1;32m✓\033[0m %s\n' "$*"; }
fail() { printf '  \033[1;31m✗\033[0m %s\n' "$*"; fails=$((fails+1)); }
step() { printf '\n\033[1;34m==\033[0m %s\n' "$*"; }

# ---------------------------------------------------------------
# If an archive was supplied, stage it under a tmp dir and validate
# against the extracted source instead.
# ---------------------------------------------------------------
if [[ -n "$ARCHIVE" ]]; then
    [[ -r "$ARCHIVE" ]] || { echo "Archive not readable: $ARCHIVE" >&2; exit 1; }
    tmp="$(mktemp -d)"
    trap 'rm -rf "$tmp"' EXIT
    tar -C "$tmp" -xzf "$ARCHIVE"
    # We expect a single top-level directory (virtualmin-microweber).
    top="$(find "$tmp" -maxdepth 1 -mindepth 1 -type d | head -1)"
    [[ -n "$top" ]] || { echo "Archive is empty" >&2; exit 1; }
    SRC_DIR="$top"
    step "Validating extracted archive at $SRC_DIR"
fi

# ---------------------------------------------------------------
# 1. Required files
# ---------------------------------------------------------------
step "Required files present"
required=(
    module.info
    virtualmin-microweber-lib.pl
    virtual_feature.pl
    index.cgi
    config
    config.info
    lang/en
    help/intro.html
    scripts/install-microweber.sh
    scripts/uninstall-microweber.sh
    scripts/scan-installations.sh
)
for r in "${required[@]}"; do
    if [[ -e "$SRC_DIR/$r" ]]; then
        ok "$r"
    else
        fail "$r (missing)"
    fi
done

# ---------------------------------------------------------------
# 2. module.info fields
# ---------------------------------------------------------------
step "module.info fields"
for key in desc version category depends; do
    if grep -qE "^${key}=" "$SRC_DIR/module.info"; then
        ok "$key=$(grep "^${key}=" "$SRC_DIR/module.info" | cut -d= -f2-)"
    else
        fail "$key missing"
    fi
done

# Virtualmin plugins must depend on virtual-server.
if grep -qE '^depends=.*\bvirtual-server\b' "$SRC_DIR/module.info"; then
    ok "depends includes virtual-server"
else
    fail "depends does not include virtual-server"
fi

# ---------------------------------------------------------------
# 3. Perl syntax
# ---------------------------------------------------------------
step "Perl syntax"
# Stub WebminCore so syntax check doesn't require Webmin installed.
stub="$(mktemp -d)"
cat >"$stub/WebminCore.pm" <<'EOF'
package WebminCore;
sub import {
  my $caller = caller;
  no strict 'refs';
  for my $sym (qw(init_config foreign_require foreign_check http_download
                  http_post urlize html_escape ui_print_header ui_print_footer
                  ui_hr ui_alert_box make_dir backquote_logged has_command
                  parse_http_url webmin_log)) {
    *{"${caller}::${sym}"} = sub { };
  }
}
1;
EOF
while IFS= read -r -d '' f; do
    if perl -I"$stub" -c "$f" >/dev/null 2>"$stub/err"; then
        ok "$(basename "$f")"
    else
        fail "$(basename "$f"): $(head -1 "$stub/err")"
    fi
done < <(find "$SRC_DIR" -type f \( -name '*.pl' -o -name '*.cgi' \) -print0)
rm -rf "$stub"

# ---------------------------------------------------------------
# 4. Bash syntax
# ---------------------------------------------------------------
step "Bash syntax"
while IFS= read -r -d '' f; do
    if bash -n "$f" 2>/dev/null; then
        ok "$(basename "$f")"
    else
        fail "$(basename "$f")"
    fi
done < <(find "$SRC_DIR/scripts" -maxdepth 1 -type f -name '*.sh' -print0 2>/dev/null)

# ---------------------------------------------------------------
# 5. config / config.info consistency
# ---------------------------------------------------------------
step "config / config.info keys match"
c_keys=$(awk -F= '!/^\s*(#|$)/ {print $1}' "$SRC_DIR/config" | sort -u)
i_keys=$(awk -F= '!/^\s*(#|$)/ {print $1}' "$SRC_DIR/config.info" | sort -u)
missing=$(comm -23 <(echo "$c_keys") <(echo "$i_keys") || true)
extra=$(comm -13 <(echo "$c_keys") <(echo "$i_keys") || true)
if [[ -z "$missing" && -z "$extra" ]]; then
    ok "$(echo "$c_keys" | wc -l) keys match"
else
    [[ -n "$missing" ]] && fail "keys in config but not config.info: $missing"
    [[ -n "$extra" ]]   && fail "keys in config.info but not config: $extra"
fi

# ---------------------------------------------------------------
# 6. Script executability
# ---------------------------------------------------------------
step "Executable bits"
for f in "$SRC_DIR/index.cgi" \
         "$SRC_DIR/scripts/install-microweber.sh" \
         "$SRC_DIR/scripts/uninstall-microweber.sh" \
         "$SRC_DIR/scripts/scan-installations.sh"; do
    if [[ -x "$f" ]]; then
        ok "$(basename "$f")"
    else
        fail "$(basename "$f") is not executable"
    fi
done

# ---------------------------------------------------------------
# 7. scan-installations.sh runtime smoke test
# ---------------------------------------------------------------
step "scan-installations.sh smoke test"
sample="$(mktemp -d)"
mkdir -p "$sample/alice/microweber/config"
printf "2.0.1\n" > "$sample/alice/microweber/version.txt"
printf "<?php return [];\n" > "$sample/alice/microweber/config/microweber.php"
ln -s "$sample/alice/microweber/public" "$sample/alice/public_html"

out="$("$SRC_DIR/scripts/scan-installations.sh" "$sample" 2>/dev/null)"
if echo "$out" | grep -q '"install_path":"'"$sample"'/alice/microweber"'; then
    ok "emits expected JSON row"
else
    fail "unexpected scanner output: $out"
fi
rm -rf "$sample"

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '\033[1;32mAll checks passed.\033[0m\n'
    exit 0
else
    printf '\033[1;31m%d check(s) failed.\033[0m\n' "$fails"
    exit 1
fi

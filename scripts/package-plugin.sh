#!/usr/bin/env bash
# package-plugin.sh
# Packages the Virtualmin plugin source under plugin/ into a .wbm.gz
# archive suitable for installation via:
#   • Webmin → Webmin Configuration → Webmin Modules → "From uploaded file"
#   • or the `install-module.pl` CLI: `./install-module.pl /path/to/file.wbm.gz`
#
# A .wbm.gz is simply a gzipped tarball whose top-level directory matches
# the Webmin module name. For this project the module name is
# "virtualmin-microweber", so the archive unpacks to that directory name
# regardless of what we call it on disk (plugin/).
#
# Usage:
#   scripts/package-plugin.sh [--out=dist] [--version=1.0.0]

set -euo pipefail

readonly REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
readonly PLUGIN_SRC="$REPO_ROOT/plugin"
readonly MODULE_NAME="virtualmin-microweber"

OUT_DIR="$REPO_ROOT/dist"
VERSION=""

for arg in "$@"; do
    case "$arg" in
        --out=*)     OUT_DIR="${arg#*=}" ;;
        --version=*) VERSION="${arg#*=}" ;;
        -h|--help)
            sed -n '1,17p' "$0"
            exit 0
            ;;
        *)
            echo "Unknown argument: $arg" >&2
            exit 1
            ;;
    esac
done

log() { printf '[package-plugin] %s\n' "$*"; }
die() { printf '[package-plugin][ERROR] %s\n' "$*" >&2; exit 1; }

# ---------------------------------------------------------------
# Guards
# ---------------------------------------------------------------
[[ -d "$PLUGIN_SRC" ]]              || die "Plugin source not found: $PLUGIN_SRC"
[[ -f "$PLUGIN_SRC/module.info" ]]  || die "Not a Webmin module — missing module.info"
command -v tar     >/dev/null 2>&1  || die "tar is required"
command -v gzip    >/dev/null 2>&1  || die "gzip is required"

# ---------------------------------------------------------------
# Version
# ---------------------------------------------------------------
# Fall back to the version= line in module.info if the caller didn't pass
# --version. This keeps the archive filename in sync with the module
# manifest without needing to duplicate the number.
if [[ -z "$VERSION" ]]; then
    VERSION="$(awk -F= '/^version=/ {print $2; exit}' "$PLUGIN_SRC/module.info")"
fi
[[ -n "$VERSION" ]] || die "Could not determine plugin version"

log "Module:  $MODULE_NAME"
log "Version: $VERSION"
log "Output:  $OUT_DIR"

# ---------------------------------------------------------------
# Syntax sanity checks — fail fast rather than shipping a broken module
# ---------------------------------------------------------------
log "Running syntax checks..."

# Webmin ships its own WebminCore module on target hosts. Build hosts
# usually don't have it, so we stub the symbols our files import so
# `perl -c` can resolve `use WebminCore`.
stub="$(mktemp -d)"
cat >"$stub/WebminCore.pm" <<'STUB'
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
STUB

while IFS= read -r -d '' pl; do
    perl -I"$stub" -c "$pl" >/dev/null 2>&1 || die "Perl syntax error in: $pl"
done < <(find "$PLUGIN_SRC" -type f \( -name '*.pl' -o -name '*.cgi' \) -print0)

while IFS= read -r -d '' sh; do
    bash -n "$sh" || die "Bash syntax error in: $sh"
done < <(find "$PLUGIN_SRC/scripts" -maxdepth 1 -type f -name '*.sh' -print0 2>/dev/null)

# ---------------------------------------------------------------
# Stage under the module name
# ---------------------------------------------------------------
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE" "$stub"' EXIT

STAGE_MOD="$STAGE/$MODULE_NAME"
mkdir -p "$STAGE_MOD"

# Copy everything except common junk + developer-only files. Webmin
# consumes module.info / config / config.info / lang/* / help/* /
# *.pl / *.cgi / scripts/*.sh at runtime — markdown docs are for
# people reading the source tree, not the installed module. We use
# a file-by-file copy so the result is independent of whether the
# host has rsync installed.
tar -C "$PLUGIN_SRC" \
    --exclude='.DS_Store' \
    --exclude='*.swp' \
    --exclude='*.bak' \
    --exclude='*.md' \
    -cf - . \
    | tar -C "$STAGE_MOD" -xf -

# Ensure CGI + shell scripts are executable in the archive regardless
# of the permissions in the working tree.
find "$STAGE_MOD" -type f \( -name '*.cgi' -o -name '*.sh' \) -exec chmod 0755 {} +
find "$STAGE_MOD" -type f -name '*.pl' -exec chmod 0644 {} +
chmod 0644 "$STAGE_MOD/module.info"

# ---------------------------------------------------------------
# Produce the archive
# ---------------------------------------------------------------
mkdir -p "$OUT_DIR"
ARCHIVE="$OUT_DIR/${MODULE_NAME}-${VERSION}.wbm.gz"

tar -C "$STAGE" -czf "$ARCHIVE" "$MODULE_NAME"

SIZE="$(du -h "$ARCHIVE" | cut -f1)"
log "Wrote $ARCHIVE ($SIZE)"

# Also write a short manifest next to the archive for easy inspection.
MANIFEST="${ARCHIVE%.wbm.gz}.files.txt"
tar -tzf "$ARCHIVE" | sort > "$MANIFEST"
log "Manifest $MANIFEST ($(wc -l < "$MANIFEST") entries)"

# Optional checksum so release pipelines can verify integrity.
if command -v sha256sum >/dev/null 2>&1; then
    ( cd "$OUT_DIR" && sha256sum "$(basename "$ARCHIVE")" > "${ARCHIVE}.sha256" )
    log "Checksum ${ARCHIVE}.sha256"
fi

log "Done."

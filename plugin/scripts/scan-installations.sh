#!/usr/bin/env bash
# scan-installations.sh
# Walks Virtualmin's domain homes and emits one JSON line per detected
# Microweber installation. Used by:
#   • the Laravel dashboard's microweber:scan-installations artisan command
#     to reconcile its database with on-disk reality;
#   • the Webmin module's ad-hoc diagnostics screen.
#
# Usage:
#   scan-installations.sh [home_root]
#
#   home_root : directory that contains per-domain home dirs.
#               Defaults to /home.
#
# Output (NDJSON):
#   {"home":"/home/foo","user":"foo","install_path":"/home/foo/microweber",
#    "version":"2.0.1","public_html_symlink":true}
#
# Exit code:
#   0 always — an empty result is a valid result.

set -euo pipefail

readonly HOME_ROOT="${1:-/home}"

[[ -d "$HOME_ROOT" ]] || { echo "scan-installations: $HOME_ROOT not a directory" >&2; exit 0; }

# json_escape <string>   — minimal JSON string escaping for bash.
json_escape() {
    local s="$1"
    s="${s//\\/\\\\}"
    s="${s//\"/\\\"}"
    s="${s//$'\n'/\\n}"
    s="${s//$'\r'/\\r}"
    s="${s//$'\t'/\\t}"
    printf '%s' "$s"
}

# Peek at an installed Microweber's reported version if we can find one.
read_mw_version() {
    local install_path="$1"
    local candidate

    # shared-server-scripts / symlink installs keep version.txt at the root.
    for candidate in \
        "$install_path/version.txt" \
        "$install_path/src/version.txt" \
        "$install_path/VERSION"
    do
        if [[ -r "$candidate" ]]; then
            head -n1 "$candidate" | tr -d '\r\n' | head -c 32
            return
        fi
    done

    # Fallback: grep the config for a MICROWEBER_VERSION line.
    if [[ -r "$install_path/config/microweber.php" ]]; then
        grep -m1 -oE "'version'\s*=>\s*'[^']+'" \
            "$install_path/config/microweber.php" 2>/dev/null \
            | sed -E "s/.*'([^']+)'.*/\1/"
        return
    fi

    printf ''
}

# Iterate top-level entries of HOME_ROOT. We treat every directory as a
# candidate virtual server home; only those that contain a functional
# microweber install are emitted.
for home in "$HOME_ROOT"/*; do
    [[ -d "$home" ]] || continue

    install_path="$home/microweber"
    public_html="$home/public_html"

    # Must look like a real Microweber install.
    [[ -f "$install_path/config/microweber.php" ]] || continue

    user="$(stat -c '%U' "$home" 2>/dev/null || echo '')"
    version="$(read_mw_version "$install_path")"

    symlink_ok="false"
    if [[ -L "$public_html" ]]; then
        target="$(readlink -f "$public_html" 2>/dev/null || true)"
        [[ "$target" == "$install_path/public" ]] && symlink_ok="true"
    fi

    printf '{'
    printf '"home":"%s",'              "$(json_escape "$home")"
    printf '"user":"%s",'              "$(json_escape "$user")"
    printf '"install_path":"%s",'      "$(json_escape "$install_path")"
    printf '"version":"%s",'           "$(json_escape "$version")"
    printf '"public_html_symlink":%s'  "$symlink_ok"
    printf '}\n'
done

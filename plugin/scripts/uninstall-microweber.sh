#!/usr/bin/env bash
# uninstall-microweber.sh
# Removes the Microweber installation from a Virtualmin virtual server.
#
# Invoked by virtual_feature.pl::feature_delete when a domain is deleted
# or the Microweber feature is disabled. Aims to be idempotent and safe:
# it refuses to touch anything outside of the install_path argument.
#
# Usage:
#   uninstall-microweber.sh <install_path> <public_html>

set -euo pipefail

if [[ $# -lt 2 ]]; then
    echo "Usage: $0 <install_path> <public_html>" >&2
    exit 2
fi

readonly INSTALL_PATH="$1"
readonly PUBLIC_HTML="$2"

log() { printf '[uninstall-microweber] %s\n' "$*"; }
die() { printf '[uninstall-microweber][ERROR] %s\n' "$*" >&2; exit 1; }

# ---------------------------------------------------------------
# Safety: refuse to rm paths that aren't clearly a /home/*/microweber.
# This guards against accidental wipes if a caller passes the wrong arg.
# ---------------------------------------------------------------
case "$INSTALL_PATH" in
    /home/*/microweber|/home/*/microweber/) ;;
    *)
        die "Refusing to remove install path outside /home/*/microweber: $INSTALL_PATH"
        ;;
esac

# ---------------------------------------------------------------
# 1. Remove public_html symlink (only if it actually points at us)
# ---------------------------------------------------------------
if [[ -L "$PUBLIC_HTML" ]]; then
    current_target="$(readlink -f "$PUBLIC_HTML" || true)"
    if [[ "$current_target" == "$INSTALL_PATH/public" ]]; then
        log "Removing symlink $PUBLIC_HTML"
        rm -f "$PUBLIC_HTML"
    else
        log "public_html symlink does not point at us ($current_target) — leaving it"
    fi
fi

# ---------------------------------------------------------------
# 2. Restore original public_html from backup if one exists
# ---------------------------------------------------------------
backup="${PUBLIC_HTML}_old"
if [[ -d "$backup" && ! -e "$PUBLIC_HTML" ]]; then
    log "Restoring original public_html from $backup"
    mv "$backup" "$PUBLIC_HTML"
elif [[ ! -e "$PUBLIC_HTML" ]]; then
    # Give Virtualmin a plain directory back so the web feature stays sane.
    log "Creating empty public_html at $PUBLIC_HTML"
    mkdir -p "$PUBLIC_HTML"
fi

# ---------------------------------------------------------------
# 3. Remove the microweber directory
# ---------------------------------------------------------------
if [[ -d "$INSTALL_PATH" ]]; then
    log "Removing $INSTALL_PATH"
    rm -rf "$INSTALL_PATH"
else
    log "Install path already absent: $INSTALL_PATH"
fi

log "Microweber uninstalled from $PUBLIC_HTML"

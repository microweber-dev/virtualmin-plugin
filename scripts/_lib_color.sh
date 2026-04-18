# shellcheck shell=bash
# scripts/_lib_color.sh
#
# Shared NO_COLOR / non-TTY-aware ANSI escape helper for the
# verify-*.sh + simulate-*.sh scripts. Each script sources this
# file near the top and uses the exported $C_GREEN / $C_RED /
# $C_BLUE / $C_YELLOW / $C_BOLD / $C_RESET variables in its
# `ok()` / `fail()` / `step()` printf templates.
#
# The colours are intentionally short, named for the role they
# play (success, failure, heading, warning) — not the literal
# colour code — so a future palette change doesn't ripple across
# every caller.
#
# Disablers, in priority order:
#   1. `NO_COLOR=1` (the no-color.org standard) — set anywhere,
#      always wins. Operators piping output to `journalctl` /
#      `grep` / `less` without `-R` should set this.
#   2. Stdout is not a TTY (`[[ ! -t 1 ]]`) — auto-detect, so
#      redirecting to a file, piping to another process, or
#      capturing the output in CI also yields plain text.
#
# Usage in a calling script:
#   source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
#   ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
#   fail() { printf '  %s✗%s %s\n' "$C_RED"   "$C_RESET" "$*"; fails=$((fails+1)); }
#   step() { printf '\n%s==%s %s\n'  "$C_BLUE"  "$C_RESET" "$*"; }

if [[ "${NO_COLOR:-}" == "" && -t 1 ]]; then
    C_RESET=$'\033[0m'
    C_BOLD=$'\033[1m'
    C_RED=$'\033[1;31m'
    C_GREEN=$'\033[1;32m'
    C_YELLOW=$'\033[1;33m'
    C_BLUE=$'\033[1;34m'
else
    C_RESET=''
    C_BOLD=''
    C_RED=''
    C_GREEN=''
    C_YELLOW=''
    C_BLUE=''
fi

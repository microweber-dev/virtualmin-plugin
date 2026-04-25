#!/usr/bin/env bash
# api-lifecycle-test.sh
#
# End-to-end full-lifecycle exerciser for the dashboard API. Walks
# every state transition a real-world MW site goes through:
#
#   create → poll → modify → disable → enable → terminate
#
# Each step calls a different API endpoint, so a green run proves
# that all six lifecycle verbs (POST/GET/PATCH/POST disable/POST
# enable/DELETE) hold together against the live host.
#
# Companion to scripts/api-client-test.sh — that script covers the
# happy create+delete path; this one drills the full PhyrePanel-
# parity surface.
#
# Exits 0 on success, non-zero on first failed step.
#
# Usage:
#   scripts/api-lifecycle-test.sh [flags]
#
# Flags (all optional, sensible defaults shown):
#   --key KEY           X-Api-Key header      ($MW_API_KEY)
#   --secret SECRET     X-Api-Secret header   ($MW_API_SECRET)
#   --base URL          API base URL          (https://localhost:8443/api)
#   --domain FQDN       Site to drive         (mw-lifecycle.example.com)
#   --password PW       Initial admin password (Lifecycle2026Rx)
#   --new-description S Description for PATCH (Updated by lifecycle test)
#   --suspend-reason S  --why for disable      (planned maintenance)
#   --poll-timeout S    install poll cap      (180)
#   --keep              skip the final DELETE (off — default cleans up)
#   -h|--help           this help

set -euo pipefail

readonly REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
# shellcheck source=scripts/_lib_color.sh
if [[ -r "$REPO_ROOT/scripts/_lib_color.sh" ]]; then
    source "$REPO_ROOT/scripts/_lib_color.sh"
else
    C_GREEN=''; C_RED=''; C_BLUE=''; C_YELLOW=''; C_BOLD=''; C_RESET=''
fi

ok()   { printf '  %s✓%s %s\n'   "$C_GREEN"  "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n'   "$C_RED"    "$C_RESET" "$*" >&2; exit 1; }
warn() { printf '  %s!%s %s\n'   "$C_YELLOW" "$C_RESET" "$*" >&2; }
step() { printf '\n%s==%s %s\n'  "$C_BLUE"   "$C_RESET" "$*"; }

API_KEY="${MW_API_KEY:-}"
API_SECRET="${MW_API_SECRET:-}"
BASE="${MW_API_BASE:-https://localhost:8443/api}"
DOMAIN="mw-lifecycle.example.com"
PASSWORD="Lifecycle2026Rx"
NEW_DESC="Updated by lifecycle test"
WHY="planned maintenance"
POLL_TIMEOUT=180
KEEP=0

while [[ $# -gt 0 ]]; do
    case "$1" in
        --key)             API_KEY="$2"; shift 2 ;;
        --secret)          API_SECRET="$2"; shift 2 ;;
        --base)            BASE="$2"; shift 2 ;;
        --domain)          DOMAIN="$2"; shift 2 ;;
        --password)        PASSWORD="$2"; shift 2 ;;
        --new-description) NEW_DESC="$2"; shift 2 ;;
        --suspend-reason)  WHY="$2"; shift 2 ;;
        --poll-timeout)    POLL_TIMEOUT="$2"; shift 2 ;;
        --keep)            KEEP=1; shift ;;
        -h|--help)         sed -n '1,33p' "$0"; exit 0 ;;
        *) fail "Unknown argument: $1" ;;
    esac
done

[[ -n "$API_KEY"    ]] || fail "API key missing (set \$MW_API_KEY or pass --key)"
[[ -n "$API_SECRET" ]] || fail "API secret missing (set \$MW_API_SECRET or pass --secret)"
command -v curl >/dev/null 2>&1 || fail "curl is required"

AUTH=(-H "X-Api-Key: $API_KEY" -H "X-Api-Secret: $API_SECRET")

# HTTP helper. Sets globals: status, body
# --max-time 320 covers the 300s CLI timeout + nginx fastcgi_read_timeout
# headroom — modify/disable/enable routinely take 30-120s on the
# operator host (Apache + DNS + supervisor reloads).
http_request() {
    local method="$1" url="$2" body_json="${3:-}"
    local args=(-sk --connect-timeout 10 --max-time 320 -X "$method" -w '\n%{http_code}' "${AUTH[@]}")
    if [[ -n "$body_json" ]]; then
        args+=(-H 'Content-Type: application/json' -d "$body_json")
    fi
    local resp
    resp=$(curl "${args[@]}" "$url" 2>/dev/null || echo $'\n000')
    status="${resp##*$'\n'}"
    body="${resp%$'\n'*}"
}

expect() {
    local want="$1" what="$2"
    if [[ "$status" == "$want" ]]; then
        ok "$what (HTTP $status)"
    else
        fail "$what — expected HTTP $want, got $status: $(printf '%s' "$body" | head -c 200)"
    fi
}

retry_on_502() {
    # Re-runs the same http_request up to 3x with 5s backoff if the
    # status is transient — 502/503 from nginx (FPM mid-restart),
    # 504 from nginx (FPM unresponsive), 000 from curl (connection
    # refused / timed out — usually FPM socket gone). Virtualmin's
    # create-domain + modify-domain both restart php8.4-fpm
    # mid-flight, and our pool lives in that tree, so transient
    # blips are expected during write ops.
    local method="$1" url="$2" body_json="${3:-}"
    for attempt in 1 2 3; do
        http_request "$method" "$url" "$body_json"
        case "$status" in
            000|502|503|504)
                if (( attempt < 3 )); then
                    warn "transient $status from upstream (attempt $attempt/3) — retrying in 10s"
                    sleep 10
                    continue
                fi
                ;;
        esac
        return
    done
}

# --------------------------------------------------------------
# 1. CREATE
# --------------------------------------------------------------
step "1. CREATE — POST $BASE/domains"
body=$(cat <<JSON
{"domain":"$DOMAIN","password":"$PASSWORD","description":"Lifecycle test — initial create","template":"default","language":"en"}
JSON
)
retry_on_502 POST "$BASE/domains" "$body"
expect 202 "queued"

# --------------------------------------------------------------
# 2. POLL until installed
# --------------------------------------------------------------
step "2. POLL — GET $BASE/installations?domain=$DOMAIN"
deadline=$(( SECONDS + POLL_TIMEOUT ))
installed=0
while (( SECONDS < deadline )); do
    http_request GET "$BASE/installations?domain=$DOMAIN"
    if [[ "$status" == "200" ]] && printf '%s' "$body" | grep -q "\"domain_name\":\"$DOMAIN\""; then
        installed=1
        ok "installation row appeared"
        break
    fi
    sleep 10
done
(( installed == 1 )) || fail "timed out after ${POLL_TIMEOUT}s waiting for install"

# --------------------------------------------------------------
# 3. MODIFY (description)
# --------------------------------------------------------------
step "3. MODIFY — PATCH $BASE/domains/$DOMAIN"
retry_on_502 PATCH "$BASE/domains/$DOMAIN" "{\"description\":\"$NEW_DESC\"}"
expect 200 "description updated"

# --------------------------------------------------------------
# 4. DISABLE (suspend)
# --------------------------------------------------------------
step "4. DISABLE — POST $BASE/domains/$DOMAIN/disable"
retry_on_502 POST "$BASE/domains/$DOMAIN/disable" "{\"why\":\"$WHY\"}"
expect 200 "domain disabled (suspend)"

# --------------------------------------------------------------
# 5. ENABLE (resume)
# --------------------------------------------------------------
step "5. ENABLE — POST $BASE/domains/$DOMAIN/enable"
retry_on_502 POST "$BASE/domains/$DOMAIN/enable"
expect 200 "domain re-enabled"

# --------------------------------------------------------------
# 6. TERMINATE (delete) — opt-out via --keep
# --------------------------------------------------------------
if (( KEEP == 1 )); then
    step "6. TERMINATE — skipped (--keep)"
    warn "domain $DOMAIN left running — re-run without --keep to clean up"
else
    step "6. TERMINATE — DELETE $BASE/domains/$DOMAIN"
    retry_on_502 DELETE "$BASE/domains/$DOMAIN"
    expect 200 "domain deleted"
fi

printf '\n%sFull lifecycle passed: create → modify → disable → enable → terminate%s\n' "$C_GREEN" "$C_RESET"

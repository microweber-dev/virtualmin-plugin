#!/usr/bin/env bash
# api-client-test.sh
#
# End-to-end HTTP client test for the dashboard API. Drives the full
# PhyrePanel-style site-provisioning flow (health probe → auth check
# → site create → install poll → detail fetch → optional cleanup)
# using only curl, so it runs anywhere bash + curl are available.
#
# Useful both as an operator smoke test after a deploy and as a
# worked example for external integrations — every call shows the
# exact endpoint, headers, body, status, and how to interpret the
# async 202 response that POST /api/domains returns.
#
# Exits 0 on success, non-zero on the first failed step.
#
# Usage:
#   scripts/api-client-test.sh [flags]
#
# Flags (all optional, sensible defaults shown):
#   --key KEY           X-Api-Key header      ($MW_API_KEY or prompt)
#   --secret SECRET     X-Api-Secret header   ($MW_API_SECRET or prompt)
#   --base URL          API base URL          (https://localhost:8443/api)
#   --domain FQDN       Site to create        (mw-apitest.example.com)
#   --password PW       Site admin password   (ApiTest2026Rx)
#   --template T        MW template override  (default)
#   --language L        MW locale override    (en)
#   --install-type T    symlink|standalone    (symlink)
#   --db-driver D       sqlite|mysql          (sqlite)
#   --poll-timeout S    seconds to wait       (180)
#   --cleanup           delete the site at the end (off)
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
note() { printf '    %s\n' "$*"; }

# --------------------------------------------------------------
# Argument parsing
# --------------------------------------------------------------
API_KEY="${MW_API_KEY:-}"
API_SECRET="${MW_API_SECRET:-}"
BASE="${MW_API_BASE:-https://localhost:8443/api}"
DOMAIN="mw-apitest.example.com"
PASSWORD="ApiTest2026Rx"
TEMPLATE="default"
LANGUAGE="en"
INSTALL_TYPE="symlink"
DB_DRIVER="sqlite"
POLL_TIMEOUT=180
CLEANUP=0

while [[ $# -gt 0 ]]; do
    case "$1" in
        --key)          API_KEY="$2"; shift 2 ;;
        --secret)       API_SECRET="$2"; shift 2 ;;
        --base)         BASE="$2"; shift 2 ;;
        --domain)       DOMAIN="$2"; shift 2 ;;
        --password)     PASSWORD="$2"; shift 2 ;;
        --template)     TEMPLATE="$2"; shift 2 ;;
        --language)     LANGUAGE="$2"; shift 2 ;;
        --install-type) INSTALL_TYPE="$2"; shift 2 ;;
        --db-driver)    DB_DRIVER="$2"; shift 2 ;;
        --poll-timeout) POLL_TIMEOUT="$2"; shift 2 ;;
        --cleanup)      CLEANUP=1; shift ;;
        -h|--help)      sed -n '1,37p' "$0"; exit 0 ;;
        *) fail "Unknown argument: $1" ;;
    esac
done

[[ -n "$API_KEY"    ]] || fail "API key missing (set \$MW_API_KEY or pass --key)"
[[ -n "$API_SECRET" ]] || fail "API secret missing (set \$MW_API_SECRET or pass --secret)"
command -v curl >/dev/null 2>&1 || fail "curl is required"

AUTH=(-H "X-Api-Key: $API_KEY" -H "X-Api-Secret: $API_SECRET")
CURL_OPTS=(-sk --connect-timeout 10 --max-time 60)

# --------------------------------------------------------------
# Helpers
# --------------------------------------------------------------
# Extract a top-level JSON string field. curl + awk — no jq dependency.
json_str() {
    # $1=body, $2=field
    printf '%s' "$1" | awk -v k="\"$2\"" '
        { gsub(/\r/, ""); buf = buf $0 }
        END {
            # naive: matches "key":"value" with backslash-escaped quotes ignored.
            n = index(buf, k ":"); if (!n) exit
            s = substr(buf, n + length(k) + 1)
            sub(/^[[:space:]]*/, "", s)
            if (substr(s, 1, 1) != "\"") exit
            out = ""
            for (i = 2; i <= length(s); i++) {
                c = substr(s, i, 1)
                if (c == "\\") { out = out substr(s, i, 2); i++ }
                else if (c == "\"") { print out; exit }
                else out = out c
            }
        }'
}

# HTTP status code + body, separated by a null byte for safety.
http_request() {
    local method="$1" url="$2" body="${3:-}"
    local args=("${CURL_OPTS[@]}" -X "$method" -w '\n%{http_code}' "${AUTH[@]}")
    if [[ -n "$body" ]]; then
        args+=(-H 'Content-Type: application/json' -d "$body")
    fi
    curl "${args[@]}" "$url" 2>/dev/null
}

# Split the combined body+status into variables $body and $status.
split_resp() {
    local resp="$1"
    status="${resp##*$'\n'}"
    body="${resp%$'\n'*}"
}

# --------------------------------------------------------------
# 1. Preflight: public /health (no auth)
# --------------------------------------------------------------
step "1. Preflight — GET $BASE/health (public)"
resp=$(curl "${CURL_OPTS[@]}" -w '\n%{http_code}' "$BASE/health" 2>/dev/null || echo 'FAIL')
[[ "$resp" == "FAIL" ]] && fail "could not reach $BASE/health — is the dashboard up?"
split_resp "$resp"
[[ "$status" == "200" ]] || fail "health returned $status, body: $body"
svc=$(json_str "$body" service)
ver=$(json_str "$body" version)
ok "dashboard reachable (service=$svc version=$ver)"

# --------------------------------------------------------------
# 2. Credential check: GET /domains
# --------------------------------------------------------------
# Virtualmin restarts php8.4-fpm system-wide when create-domain
# registers a new pool; back-to-back client runs can catch the
# dashboard's pool mid-reload, so retry transient 502s up to 3x
# with a 5s backoff. 401 (auth) stays fatal on the first try —
# retrying won't change bad creds.
step "2. Auth check — GET $BASE/domains"
auth_status=""
for attempt in 1 2 3; do
    resp=$(http_request GET "$BASE/domains")
    split_resp "$resp"
    auth_status="$status"
    case "$status" in
        200) ok "credentials accepted"; break ;;
        401) fail "401 Unauthorized — check --key / --secret" ;;
        502|503)
            if (( attempt < 3 )); then
                warn "transient $status from upstream (attempt $attempt/3) — retrying in 5s"
                sleep 5
                continue
            fi
            fail "persistent $status after 3 attempts — is php-fpm healthy?"
            ;;
        *)   fail "unexpected status $status, body: $body" ;;
    esac
done

# --------------------------------------------------------------
# 3. Create the site
# --------------------------------------------------------------
step "3. Site create — POST $BASE/domains"
note "body: {domain:$DOMAIN, template:$TEMPLATE, language:$LANGUAGE,"
note "       install_type:$INSTALL_TYPE, db_driver:$DB_DRIVER}"
body=$(cat <<JSON
{"domain":"$DOMAIN","password":"$PASSWORD","template":"$TEMPLATE","language":"$LANGUAGE","install_type":"$INSTALL_TYPE","db_driver":"$DB_DRIVER","description":"api-client-test.sh run"}
JSON
)
resp=$(http_request POST "$BASE/domains" "$body")
split_resp "$resp"
[[ "$status" == "202" ]] || fail "expected 202 Accepted, got $status: $body"
ok "queued (202) — check_progress URL in response"

# --------------------------------------------------------------
# 4. Poll /installations until the row appears
# --------------------------------------------------------------
step "4. Poll — GET $BASE/installations?domain=$DOMAIN"
deadline=$(( SECONDS + POLL_TIMEOUT ))
installed=0
while (( SECONDS < deadline )); do
    resp=$(http_request GET "$BASE/installations?domain=$DOMAIN")
    split_resp "$resp"
    [[ "$status" == "200" ]] || { warn "poll got status $status (retrying)"; sleep 5; continue; }
    # crude check — look for the domain in the response body
    if printf '%s' "$body" | grep -q "\"domain_name\":\"$DOMAIN\""; then
        installed=1
        ok "installation row appeared after $(( SECONDS - (deadline - POLL_TIMEOUT) ))s"
        break
    fi
    sleep 10
done
(( installed == 1 )) || fail "timed out after ${POLL_TIMEOUT}s — check supervisor queue worker logs"

# --------------------------------------------------------------
# 5. Fetch the full domain record
# --------------------------------------------------------------
step "5. Detail — GET $BASE/domains/$DOMAIN"
resp=$(http_request GET "$BASE/domains/$DOMAIN")
split_resp "$resp"
[[ "$status" == "200" ]] || fail "domain detail returned $status"
ok "domain detail fetched"

# --------------------------------------------------------------
# 6. Optional cleanup
# --------------------------------------------------------------
if (( CLEANUP == 1 )); then
    step "6. Cleanup — DELETE $BASE/domains/$DOMAIN"
    resp=$(http_request DELETE "$BASE/domains/$DOMAIN")
    split_resp "$resp"
    [[ "$status" == "200" ]] || fail "delete returned $status: $body"
    ok "domain deleted"
else
    warn "skip cleanup — pass --cleanup to DELETE the site at the end"
fi

printf '\n%sAll API checks passed.%s\n' "$C_GREEN" "$C_RESET"

#!/usr/bin/env bash
# verify-dashboard-nginx.sh
# Operator-runnable check that the Microweber dashboard's nginx site
# is up on the configured port (default 8443) with SSL, that the
# config validates, and that the response carries the security
# headers we baked into deploy/nginx/microweber-dashboard.conf.
#
# Designed to run on a deployed Virtualmin host (root + nginx +
# php-fpm installed by scripts/install-microweber-manager.sh) but
# also works against any host that's serving the dashboard config —
# pass --host=other.example.com to point it elsewhere.
#
# Usage:
#   sudo ./scripts/verify-dashboard-nginx.sh
#   ./scripts/verify-dashboard-nginx.sh --host=control.example.com --port=8443
#
# Exit code is 0 when every check passes, non-zero on the first
# failure so a CI / release pipeline can chain it.

set -euo pipefail

HOST="localhost"
PORT="8443"
ENABLE_NGINX_T=1

for arg in "$@"; do
    case "$arg" in
        --host=*)        HOST="${arg#*=}" ;;
        --port=*)        PORT="${arg#*=}" ;;
        --skip-nginx-t)  ENABLE_NGINX_T=0 ;;
        -h|--help)       sed -n '1,18p' "$0"; exit 0 ;;
        *)               echo "Unknown argument: $arg" >&2; exit 1 ;;
    esac
done

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED"   "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n'  "$C_BLUE"  "$C_RESET" "$*"; }

# ---------------------------------------------------------------
# 1. nginx -t — config syntax + load test
# ---------------------------------------------------------------
if [[ $ENABLE_NGINX_T -eq 1 ]] && command -v nginx >/dev/null 2>&1; then
    step "nginx -t (config validation)"
    if nginx -t >/dev/null 2>&1; then
        ok "nginx config is valid"
    else
        nginx -t 2>&1 | sed 's/^/    /'
        fail "nginx -t reports errors"
    fi
fi

# ---------------------------------------------------------------
# 2. Port listening — anything bound to PORT?
# ---------------------------------------------------------------
step "Port $PORT listener"
if command -v ss >/dev/null 2>&1; then
    if ss -tln 2>/dev/null | awk '{print $4}' | grep -Eq ":${PORT}$"; then
        ok "something is listening on :${PORT}"
    else
        fail "no listener on :${PORT}"
    fi
else
    # Best-effort fallback; ss is in iproute2, present on every modern distro.
    if (echo > "/dev/tcp/127.0.0.1/${PORT}") >/dev/null 2>&1; then
        ok "tcp connect to :${PORT} succeeded"
    else
        fail "tcp connect to :${PORT} failed"
    fi
fi

# ---------------------------------------------------------------
# 3. TLS handshake — confirm SSL is on PORT
# ---------------------------------------------------------------
step "TLS handshake on ${HOST}:${PORT}"
if command -v openssl >/dev/null 2>&1; then
    if openssl s_client -connect "${HOST}:${PORT}" -servername "$HOST" \
            -verify_return_error -showcerts </dev/null \
            >/tmp/verify-dashboard-tls.log 2>&1 \
        || grep -q "BEGIN CERTIFICATE" /tmp/verify-dashboard-tls.log; then
        ok "TLS handshake completed (cert presented)"
    else
        tail -10 /tmp/verify-dashboard-tls.log | sed 's/^/    /'
        fail "TLS handshake failed"
    fi
    rm -f /tmp/verify-dashboard-tls.log
else
    fail "openssl not available for TLS check"
fi

# ---------------------------------------------------------------
# 4. HTTPS GET — site responds + headers we configured are present
# ---------------------------------------------------------------
step "HTTPS GET https://${HOST}:${PORT}/"
if ! command -v curl >/dev/null 2>&1; then
    fail "curl not available — cannot verify response headers"
else
    headers=$(curl -ksSI --max-time 10 "https://${HOST}:${PORT}/" 2>/tmp/verify-dashboard-curl.err) || {
        cat /tmp/verify-dashboard-curl.err | sed 's/^/    /'
        rm -f /tmp/verify-dashboard-curl.err
        fail "curl HEAD failed"
        # Skip header checks if we couldn't even connect.
        : "${headers:=}"
    }
    rm -f /tmp/verify-dashboard-curl.err

    if [[ -n "$headers" ]]; then
        # Status line: anything non-5xx is acceptable for "is the site up?"
        # Filament/login often returns 302 → /admin/login or 200.
        status=$(printf '%s\n' "$headers" | awk 'NR==1 {print $2}')
        if [[ -n "$status" && ! "$status" =~ ^5 ]]; then
            ok "responded HTTP ${status}"
        else
            fail "unexpected status: ${status:-(none)}"
        fi

        for header in \
            "X-Frame-Options" \
            "X-Content-Type-Options" \
            "X-XSS-Protection" \
            "Referrer-Policy"
        do
            if printf '%s\n' "$headers" | grep -qi "^${header}:"; then
                ok "header ${header} present"
            else
                fail "header ${header} missing"
            fi
        done
    fi
fi

# ---------------------------------------------------------------
# 5. Asset round-trip: scrape the URLs the admin login page asks
# for and confirm every one is reachable through nginx. Catches the
# regression where the static-asset `location ~* \.(js|css|...)$`
# block lacks `try_files $uri /index.php?$query_string;`, which
# silently breaks Livewire's hashed asset URL and leaves the UI
# dead even though Laravel itself is up.
# ---------------------------------------------------------------
if command -v curl >/dev/null 2>&1; then
    step "Admin login page assets"
    page=$(curl -ksS --max-time 10 "https://${HOST}:${PORT}/admin/login" 2>/dev/null || true)
    if [[ -z "$page" ]]; then
        fail "could not fetch /admin/login to scrape asset list"
    else
        # Pull href= and src= URLs that point at our own host.
        urls=$(printf '%s\n' "$page" \
            | grep -oE '(href|src)="https://[^"]+"' \
            | sed -e 's|.*"https://[^/]*||' -e 's|"$||' \
            | sort -u)
        if [[ -z "$urls" ]]; then
            fail "login page had no <link>/<script> URLs to verify"
        else
            asset_fail=0
            while IFS= read -r url; do
                code=$(curl -ksS -o /dev/null -w '%{http_code}' --max-time 10 "https://${HOST}:${PORT}${url}")
                if [[ "$code" == "200" ]]; then
                    ok "asset 200: ${url}"
                else
                    fail "asset ${code}: ${url}"
                    asset_fail=1
                fi
            done <<<"$urls"
            if [[ $asset_fail -eq 0 ]]; then
                ok "all $(printf '%s\n' "$urls" | wc -l | tr -d ' ') login-page assets returned HTTP 200"
            fi
        fi
    fi
fi

# ---------------------------------------------------------------
# 6. Apache/Virtualmin sanity — :80/:443 must NOT belong to nginx
# ---------------------------------------------------------------
if command -v ss >/dev/null 2>&1; then
    step "Apache vs Nginx port sanity"
    nginx_on_apache_ports=$(ss -tlnp 2>/dev/null | grep -E ':80\b|:443\b' | grep -c nginx || true)
    if [[ "$nginx_on_apache_ports" -eq 0 ]]; then
        ok "nginx is NOT bound to :80 or :443 (good — Apache owns those)"
    else
        ss -tlnp 2>/dev/null | grep -E ':80\b|:443\b' | sed 's/^/    /'
        fail "nginx appears on :80 or :443 — Apache will fail"
    fi
fi

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sAll Nginx-on-:%s checks passed.%s\n' "$C_GREEN" "$PORT" "$C_RESET"
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

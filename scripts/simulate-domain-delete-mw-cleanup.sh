#!/usr/bin/env bash
# simulate-domain-delete-mw-cleanup.sh
# Offline end-to-end simulation of the "delete domain (or disable
# the Microweber feature) → cleanup" pipeline. Runs WITHOUT a real
# Virtualmin host so we can verify the integration logic in CI / a
# dev container.
#
# What it does:
#   1. Provisions the post-install state Virtualmin would have left:
#      a unix user + home + a microweber install dir + a public_html
#      symlink pointing into it + a public_html_old backup of the
#      original Apache content.
#   2. Invokes `plugin/scripts/uninstall-microweber.sh` with the
#      exact args feature_delete() would pass.
#   3. Asserts the install dir is gone, the symlink is removed, and
#      the original public_html was restored from public_html_old
#      with its original content intact.
#   4. Re-runs uninstall a second time (idempotency) to confirm the
#      "no backup, install already gone" path leaves an empty
#      public_html behind.
#   5. Verifies the safety guard: passing a non-/home/*/microweber
#      install_path must refuse to delete anything.
#   6. Loads `virtualmin-microweber-lib.pl` under WebminCore +
#      virtual_server stubs and calls
#      notify_laravel_dashboard("deleted", ...) against a tiny
#      Perl HTTP listener. Asserts the request arrives with the
#      right event/domain/headers.
#
# Designed to run as root inside a throwaway container.
#
# Usage:
#   sudo ./scripts/simulate-domain-delete-mw-cleanup.sh

set -euo pipefail

[[ $EUID -eq 0 ]] || { echo "Must run as root" >&2; exit 1; }

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TEST_DOMAIN="vibecode.takebesthosting.local"
TEST_USER="mwsim"
TEST_GROUP="mwsim"
TEST_HOME="/home/$TEST_USER"
TEST_INSTALL="$TEST_HOME/microweber"
TEST_PUBLIC_HTML="$TEST_HOME/public_html"
WEBHOOK_PORT=18445
WEBHOOK_LOG="/tmp/mw-webhook-receiver.log"

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED" "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE" "$C_RESET" "$*"; }

cleanup() {
    [[ -n "${WEBHOOK_PID:-}" ]] && kill "$WEBHOOK_PID" 2>/dev/null || true
    rm -rf "$TEST_HOME" "$WEBHOOK_LOG"
    userdel "$TEST_USER" 2>/dev/null || true
}
trap cleanup EXIT

# ---------------------------------------------------------------
# Helper: lay down the post-install state
# ---------------------------------------------------------------
setup_post_install_state() {
    local with_backup="$1"

    rm -rf "$TEST_HOME"
    groupadd "$TEST_GROUP" 2>/dev/null || true
    userdel "$TEST_USER" 2>/dev/null || true
    useradd -m -d "$TEST_HOME" -g "$TEST_GROUP" -s /bin/bash "$TEST_USER" 2>/dev/null

    # Install dir + the files install-microweber.sh would have left.
    mkdir -p "$TEST_INSTALL/public" "$TEST_INSTALL/storage" "$TEST_INSTALL/config"
    echo '<?php // mw stub' > "$TEST_INSTALL/public/index.php"
    echo '<?php return [];' > "$TEST_INSTALL/config/microweber.php"

    # public_html → microweber/public symlink (Virtualmin's default
    # public_html dir was replaced during install).
    rm -rf "$TEST_PUBLIC_HTML"
    ln -s "$TEST_INSTALL/public" "$TEST_PUBLIC_HTML"

    if [[ "$with_backup" == "with-backup" ]]; then
        # Original Apache content backed up by install-microweber.sh.
        mkdir -p "${TEST_PUBLIC_HTML}_old"
        echo "Apache placeholder" > "${TEST_PUBLIC_HTML}_old/index.html"
    else
        rm -rf "${TEST_PUBLIC_HTML}_old"
    fi

    chown -R "$TEST_USER:$TEST_GROUP" "$TEST_HOME"
}

# ---------------------------------------------------------------
# 1. Happy path — install present, public_html_old backup exists
# ---------------------------------------------------------------
step "Provision post-install state with public_html_old backup"
setup_post_install_state "with-backup"
[[ -d "$TEST_INSTALL" ]]                           && ok "install dir exists pre-test"        || fail "install dir missing pre-test"
[[ -L "$TEST_PUBLIC_HTML" ]]                       && ok "public_html is a symlink pre-test"  || fail "public_html not a symlink pre-test"
[[ -d "${TEST_PUBLIC_HTML}_old" ]]                 && ok "backup exists pre-test"             || fail "backup missing pre-test"
[[ -f "${TEST_PUBLIC_HTML}_old/index.html" ]]      && ok "backup has original index.html"     || fail "backup index.html missing"

step "Invoke uninstall-microweber.sh"
if "$REPO_ROOT/plugin/scripts/uninstall-microweber.sh" \
        "$TEST_INSTALL" "$TEST_PUBLIC_HTML" >/tmp/mw-uninstall.log 2>&1; then
    ok "uninstall script exited 0"
else
    cat /tmp/mw-uninstall.log | sed 's/^/    /'
    fail "uninstall script failed"
fi
rm -f /tmp/mw-uninstall.log

step "Post-uninstall state (with backup)"
[[ ! -e "$TEST_INSTALL" ]]                                  && ok "install dir removed"                      || fail "install dir still exists"
[[ ! -L "$TEST_PUBLIC_HTML" ]]                              && ok "public_html is no longer a symlink"      || fail "public_html still a symlink"
[[ -d "$TEST_PUBLIC_HTML" && ! -L "$TEST_PUBLIC_HTML" ]]    && ok "public_html restored as a real dir"      || fail "public_html not a real dir"
[[ -f "$TEST_PUBLIC_HTML/index.html" ]]                     && ok "original index.html restored"            || fail "original index.html missing"
content=$(cat "$TEST_PUBLIC_HTML/index.html" 2>/dev/null || true)
[[ "$content" == "Apache placeholder" ]]                    && ok "restored content matches backup"         || fail "restored content mismatch"
[[ ! -e "${TEST_PUBLIC_HTML}_old" ]]                        && ok "public_html_old backup consumed"         || fail "public_html_old backup still present"

# ---------------------------------------------------------------
# 2. Idempotent re-run — install absent, no backup
# ---------------------------------------------------------------
step "Idempotent re-run with no install + no backup"
rm -rf "$TEST_PUBLIC_HTML" "${TEST_PUBLIC_HTML}_old" "$TEST_INSTALL"
if "$REPO_ROOT/plugin/scripts/uninstall-microweber.sh" \
        "$TEST_INSTALL" "$TEST_PUBLIC_HTML" >/tmp/mw-uninstall.log 2>&1; then
    ok "uninstall (no-op path) exited 0"
else
    cat /tmp/mw-uninstall.log | sed 's/^/    /'
    fail "uninstall (no-op path) failed"
fi
rm -f /tmp/mw-uninstall.log
[[ -d "$TEST_PUBLIC_HTML" && ! -L "$TEST_PUBLIC_HTML" ]] \
    && ok "empty public_html created so the web feature stays sane" \
    || fail "expected an empty public_html dir after no-op uninstall"

# ---------------------------------------------------------------
# 3. Safety guard — refuses paths outside /home/*/microweber
# ---------------------------------------------------------------
step "Safety guard against unsafe install_path"
unsafe="/tmp/not-under-home/microweber"
mkdir -p "$unsafe"
echo "should-not-be-deleted" > "$unsafe/sentinel"
if "$REPO_ROOT/plugin/scripts/uninstall-microweber.sh" \
        "$unsafe" "/tmp/whatever" >/tmp/mw-uninstall.log 2>&1; then
    cat /tmp/mw-uninstall.log | sed 's/^/    /'
    fail "uninstall did NOT refuse unsafe path"
else
    ok "uninstall refused unsafe install_path"
fi
[[ -f "$unsafe/sentinel" ]] && ok "sentinel preserved (no rm fired)" \
                            || fail "sentinel was deleted!"
rm -rf "/tmp/not-under-home"
rm -f /tmp/mw-uninstall.log

# ---------------------------------------------------------------
# 4. Webhook simulation — notify_laravel_dashboard("deleted", ...)
# ---------------------------------------------------------------
step "Webhook notification (event=deleted)"

# Tiny Perl HTTP listener: one request, dump method/headers/body to log.
perl - "$WEBHOOK_PORT" "$WEBHOOK_LOG" <<'PERL' &
use strict; use warnings;
use IO::Socket::INET;
my ($port, $log) = @ARGV;
my $srv = IO::Socket::INET->new(
    LocalPort => $port, Listen => 5, ReuseAddr => 1, Proto => 'tcp',
) or die "listen $port: $!";
while (my $c = $srv->accept) {
    my $headers = "";
    while (my $line = <$c>) {
        $headers .= $line;
        last if $line =~ /^\r?\n$/;
    }
    my $clen = 0;
    $clen = $1 if $headers =~ /Content-Length:\s*(\d+)/i;
    my $body = "";
    if ($clen > 0) { read($c, $body, $clen); }
    open my $fh, ">>", $log or die "open $log: $!";
    print $fh $headers . $body . "\n--END--\n";
    close $fh;
    print $c "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok";
    close $c;
    last;
}
PERL
WEBHOOK_PID=$!
sleep 1

STUB_DIR=$(mktemp -d /tmp/mw-perl-stub-XXXXXX)
cat >"$STUB_DIR/WebminCore.pm" <<'PERL'
package WebminCore;
use IO::Socket::INET;

sub import {
    my $caller = caller;
    no strict 'refs';
    for my $sym (qw(init_config foreign_require foreign_check
                    foreign_call urlize html_escape ui_print_header
                    ui_print_footer ui_hr ui_alert_box make_dir
                    backquote_logged has_command webmin_log
                    http_download)) {
        *{"${caller}::${sym}"} = sub { 1 };
    }
    *{"${caller}::parse_http_url"} = \&_parse_http_url;
    *{"${caller}::http_post"}      = \&_http_post;
}

sub _parse_http_url {
    my ($url) = @_;
    if ($url =~ m{^(https?)://([^/:]+)(?::(\d+))?(/.*)?$}) {
        my $ssl  = ($1 eq 'https') ? 1 : 0;
        my $host = $2;
        my $port = $3 || ($ssl ? 443 : 80);
        my $page = $4 || '/';
        return ($host, $port, $page, $ssl);
    }
    return ();
}

sub _http_post {
    # Match Webmin's real 14-slot positional signature so
    # notify_laravel_dashboard's http_post call resolves the same way
    # here as in production. Headers are passed as a HASH ref
    # (matching Webmin's web-lib-funcs.pl), not an array-of-pairs.
    my ($host, $port, $page, $body,
        $dest, $err_ref, $cbfunc,
        $ssl, $user, $pass,
        $timeout, $osdn, $nocache, $headers) = @_;
    my $sock = IO::Socket::INET->new(
        PeerAddr => $host, PeerPort => $port,
        Proto => 'tcp', Timeout => $timeout || 5,
    );
    if (!$sock) { $$err_ref = "connect failed: $!" if $err_ref; return undef; }

    my $req = "POST $page HTTP/1.1\r\nHost: $host\r\n";
    if (ref($headers) eq 'HASH') {
        for my $name (keys %$headers) {
            $req .= "$name: $headers->{$name}\r\n";
        }
    }
    $req .= "Content-Length: " . length($body) . "\r\n";
    $req .= "Connection: close\r\n\r\n$body";
    print $sock $req;
    local $/; my $resp = <$sock>;
    close $sock;
    return $resp;
}
1;
PERL
cat >"$STUB_DIR/virtual_server.pm" <<'PERL'
package virtual_server;
sub first_print  { print "@_\n"; }
sub second_print { print "@_\n"; }
1;
PERL

WEBHOOK_KEY="testkey-$$"
mkdir -p /tmp/mw-config
cat >/tmp/mw-config/config <<EOF
dashboard_url=http://127.0.0.1:${WEBHOOK_PORT}
webhook_key=${WEBHOOK_KEY}
webhook_path=/api/virtualmin/webhook
webhook_timeout=3
webhook_retries=0
EOF

perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e "
    use strict; use warnings;
    use virtual_server;
    our \$module_config_directory = '/tmp/mw-config';
    our \$module_name = 'virtualmin-microweber';
    our %config = (
        dashboard_url => 'http://127.0.0.1:${WEBHOOK_PORT}',
        webhook_key   => '${WEBHOOK_KEY}',
        webhook_path  => '/api/virtualmin/webhook',
        webhook_timeout => 3,
        webhook_retries => 0,
    );
    our %text = ();
    do '$REPO_ROOT/plugin/virtualmin-microweber-lib.pl' or die \"load lib: \$@\";
    notify_laravel_dashboard('deleted',
        { dom => '${TEST_DOMAIN}', user => '${TEST_USER}',
          home => '${TEST_HOME}', id => 'sim-1' },
        { install_path => '${TEST_INSTALL}' });
" >/tmp/mw-notify.log 2>&1 || {
    cat /tmp/mw-notify.log | sed 's/^/    /'
    fail "notify_laravel_dashboard threw"
}
rm -f /tmp/mw-notify.log

sleep 1

if [[ -s "$WEBHOOK_LOG" ]]; then
    ok "webhook receiver got a request"
    grep -qE '^POST /api/virtualmin/webhook' "$WEBHOOK_LOG" \
        && ok "POST /api/virtualmin/webhook" \
        || fail "request line not POST /api/virtualmin/webhook"

    for h in 'X-Webhook-Key' 'X-Webhook-Timestamp' 'X-Webhook-Signature'; do
        if grep -qiE "^${h}:" "$WEBHOOK_LOG"; then
            ok "header ${h} present"
        else
            fail "header ${h} missing"
        fi
    done

    grep -q '"event":"deleted"' "$WEBHOOK_LOG" \
        && ok 'body has "event":"deleted"' \
        || fail 'body missing "event":"deleted"'
    grep -q "\"domain\":\"${TEST_DOMAIN}\"" "$WEBHOOK_LOG" \
        && ok 'body has matching "domain"' \
        || fail "body missing matching domain"
    grep -q "\"install_path\":\"${TEST_INSTALL}\"" "$WEBHOOK_LOG" \
        && ok 'body has matching "install_path" extra' \
        || fail "body missing install_path extra"
else
    fail "webhook receiver log empty — no request arrived"
fi

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sDomain delete → MW cleanup pipeline simulated successfully.%s\n' "" ""
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

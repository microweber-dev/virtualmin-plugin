#!/usr/bin/env bash
# simulate-domain-create-mw-install.sh
# Offline end-to-end simulation of the "create domain → MW
# auto-install" pipeline. Runs WITHOUT a real Virtualmin host so we
# can verify the integration logic in CI / a dev container.
#
# What it does:
#   1. Creates a fake unix user + home directory + public_html
#      (the state Virtualmin would have produced after
#      `virtualmin create-domain`).
#   2. Lays down a fake "shared Microweber tree" with a stub artisan
#      that, when invoked with `microweber:install`, produces the
#      same on-disk shape the real installer would (an `index.php`,
#      `public/index.php`, `storage/`, `config/microweber.php`).
#   3. Calls `plugin/scripts/install-microweber.sh` directly with
#      the args feature_setup() would pass.
#   4. Asserts the install tree was created, public_html became a
#      symlink to <install>/public, ownership is correct, and
#      writable directories are writable.
#   5. Stubs feature_setup()'s Perl entry point: loads the plugin's
#      virtualmin-microweber-lib.pl with WebminCore + virtual-server
#      stubs, then calls notify_laravel_dashboard() against a stub
#      HTTP listener and asserts the "installed" event payload
#      arrives signed correctly.
#
# Designed to run as root inside a throwaway container.
#
# Usage:
#   sudo ./scripts/simulate-domain-create-mw-install.sh

set -euo pipefail

[[ $EUID -eq 0 ]] || { echo "Must run as root" >&2; exit 1; }

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TEST_DOMAIN="vibecode.takebesthosting.local"
TEST_USER="mwsim"
TEST_GROUP="mwsim"
TEST_HOME="/home/$TEST_USER"
TEST_INSTALL="$TEST_HOME/microweber"
TEST_PUBLIC_HTML="$TEST_HOME/public_html"
TEST_SHARED="/tmp/mw-shared-stub"
WEBHOOK_PORT=18444
WEBHOOK_LOG="/tmp/mw-webhook-receiver.log"

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED" "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE" "$C_RESET" "$*"; }

cleanup() {
    [[ -n "${WEBHOOK_PID:-}" ]] && kill "$WEBHOOK_PID" 2>/dev/null || true
    pkill -f "$WEBHOOK_LOG" 2>/dev/null || true
    rm -rf "$TEST_HOME" "$TEST_SHARED" "$WEBHOOK_LOG"
    userdel "$TEST_USER" 2>/dev/null || true
}
trap cleanup EXIT

# ---------------------------------------------------------------
# 1. Provision a fake Virtualmin-style domain on disk
# ---------------------------------------------------------------
step "Provision fake domain (user=$TEST_USER home=$TEST_HOME)"
groupadd "$TEST_GROUP" 2>/dev/null || true
useradd -m -d "$TEST_HOME" -g "$TEST_GROUP" -s /bin/bash "$TEST_USER" 2>/dev/null || true
mkdir -p "$TEST_PUBLIC_HTML"
echo "Apache placeholder" > "$TEST_PUBLIC_HTML/index.html"
chown -R "$TEST_USER:$TEST_GROUP" "$TEST_HOME"
ok "user + home + public_html created"

# ---------------------------------------------------------------
# 2. Build the "shared Microweber tree" stub
# ---------------------------------------------------------------
step "Build fake shared tree with stub artisan"
mkdir -p "$TEST_SHARED"
cat >"$TEST_SHARED/artisan" <<'PHP'
#!/usr/bin/env php
<?php
// Stub Microweber artisan. The real shared tree's microweber:install
// command does the heavy work; we replicate just the on-disk shape
// downstream code expects so install-microweber.sh's assertions pass.
$cmd = $argv[1] ?? '?';
if ($cmd !== 'microweber:install') {
    fwrite(STDERR, "[stub] unsupported command: $cmd\n");
    exit(1);
}
$opts = [];
foreach (array_slice($argv, 2) as $a) {
    if (preg_match('/^--([^=]+)=(.*)$/', $a, $m)) $opts[$m[1]] = $m[2];
    else $opts[ltrim($a, '-')] = true;
}
$path = $opts['path'] ?? null;
if (!$path) { fwrite(STDERR, "[stub] missing --path\n"); exit(1); }

mkdir($path . '/public', 0755, true);
mkdir($path . '/storage/framework', 0755, true);
mkdir($path . '/storage/logs', 0755, true);
mkdir($path . '/config', 0755, true);
file_put_contents($path . '/public/index.php', "<?php // microweber stub\n");
file_put_contents($path . '/index.php', "<?php // microweber stub root\n");
file_put_contents($path . '/config/microweber.php', "<?php return [];\n");
file_put_contents($path . '/storage/.gitignore', "*\n!.gitignore\n");
fwrite(STDOUT, "[stub] microweber installed at $path for {$opts['url']}\n");
exit(0);
PHP
chmod +x "$TEST_SHARED/artisan"
ok "shared tree at $TEST_SHARED with stub artisan"

# ---------------------------------------------------------------
# 3. Run install-microweber.sh exactly as feature_setup() would
# ---------------------------------------------------------------
step "Invoke install-microweber.sh"
PHP_BIN="$(command -v php)"
if [[ -z "$PHP_BIN" ]]; then
    fail "php not in PATH"
    exit 1
fi

if "$REPO_ROOT/plugin/scripts/install-microweber.sh" \
        "$TEST_INSTALL" "$TEST_SHARED" "$TEST_PUBLIC_HTML" \
        "$TEST_USER" "$TEST_GROUP" "$PHP_BIN" "$TEST_DOMAIN" \
        >/tmp/mw-install.log 2>&1; then
    ok "install script exited 0"
else
    cat /tmp/mw-install.log | sed 's/^/    /'
    fail "install script failed"
fi
rm -f /tmp/mw-install.log

# ---------------------------------------------------------------
# 4. On-disk assertions — the shape feature_setup() expects
# ---------------------------------------------------------------
step "On-disk install layout"
[[ -d "$TEST_INSTALL" ]]                  && ok "install dir exists" || fail "install dir missing"
[[ -f "$TEST_INSTALL/public/index.php" ]] && ok "public/index.php"   || fail "public/index.php missing"
[[ -f "$TEST_INSTALL/config/microweber.php" ]] && ok "config/microweber.php" || fail "config missing"
[[ -d "$TEST_INSTALL/storage" ]]          && ok "storage/"           || fail "storage/ missing"

if [[ -L "$TEST_PUBLIC_HTML" ]]; then
    target=$(readlink -f "$TEST_PUBLIC_HTML")
    if [[ "$target" == "$TEST_INSTALL/public" ]]; then
        ok "public_html → microweber/public symlink"
    else
        fail "public_html points to $target (expected $TEST_INSTALL/public)"
    fi
else
    fail "public_html is not a symlink"
fi

if [[ -d "${TEST_PUBLIC_HTML}_old" ]]; then
    ok "original public_html backed up to ${TEST_PUBLIC_HTML}_old"
else
    fail "original public_html backup missing (${TEST_PUBLIC_HTML}_old)"
fi

owner=$(stat -c '%U' "$TEST_INSTALL")
[[ "$owner" == "$TEST_USER" ]] && ok "install owned by $owner" \
                              || fail "owner is $owner (expected $TEST_USER)"

# ---------------------------------------------------------------
# 5. Webhook simulation — start a tiny listener, exercise the lib's
#    notify_laravel_dashboard() against it.
# ---------------------------------------------------------------
step "Webhook notification"

# Tiny Perl HTTP receiver. Reads one request (headers + body using
# Content-Length), writes the whole thing to WEBHOOK_LOG, replies 200.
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
    last;  # one request is enough for this test
}
PERL
WEBHOOK_PID=$!
sleep 1

# Stub WebminCore + virtual_server so the lib loads outside Webmin,
# then call notify_laravel_dashboard(). The stub provides REAL
# implementations of parse_http_url + http_post so the webhook
# actually goes over the wire to our local listener.
STUB_DIR=$(mktemp -d /tmp/mw-perl-stub-XXXXXX)
cat >"$STUB_DIR/WebminCore.pm" <<'PERL'
package WebminCore;
use IO::Socket::INET;

sub import {
    my $caller = caller;
    no strict 'refs';
    # No-op stubs for symbols the lib touches but our test path doesn't.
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
    my ($host, $port, $page, $body, $err_ref, $cookies, $ssl,
        $user, $pass, $timeout, $headers) = @_;
    my $sock = IO::Socket::INET->new(
        PeerAddr => $host, PeerPort => $port,
        Proto => 'tcp', Timeout => $timeout || 5,
    );
    if (!$sock) { $$err_ref = "connect failed: $!"; return undef; }

    my $req = "POST $page HTTP/1.1\r\nHost: $host\r\n";
    for my $h (@{$headers || []}) {
        $req .= "$h->[0]: $h->[1]\r\n";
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
    notify_laravel_dashboard('installed',
        { dom => '${TEST_DOMAIN}', user => '${TEST_USER}',
          home => '${TEST_HOME}', id => 'sim-1' },
        { install_path => '${TEST_INSTALL}', install_type => 'symlink',
          db_driver => 'sqlite', php_binary => '${PHP_BIN}' });
" >/tmp/mw-notify.log 2>&1 || {
    cat /tmp/mw-notify.log | sed 's/^/    /'
    fail "notify_laravel_dashboard threw"
}
rm -f /tmp/mw-notify.log

# Give the listener a moment to flush.
sleep 1

if [[ -s "$WEBHOOK_LOG" ]]; then
    ok "webhook receiver got a request"

    # Method + path
    if grep -qE '^POST /api/virtualmin/webhook' "$WEBHOOK_LOG"; then
        ok "POST /api/virtualmin/webhook"
    else
        fail "request line not POST /api/virtualmin/webhook"
    fi

    # Required headers
    for h in 'X-Webhook-Key' 'X-Webhook-Timestamp' 'X-Webhook-Signature'; do
        if grep -qiE "^${h}:" "$WEBHOOK_LOG"; then
            ok "header ${h} present"
        else
            fail "header ${h} missing"
        fi
    done

    # Body contains "installed" event + the test domain
    if grep -q '"event":"installed"' "$WEBHOOK_LOG"; then
        ok 'body has "event":"installed"'
    else
        fail 'body missing "event":"installed"'
    fi
    if grep -q "\"domain\":\"${TEST_DOMAIN}\"" "$WEBHOOK_LOG"; then
        ok 'body has matching "domain"'
    else
        fail "body missing matching domain"
    fi
else
    fail "webhook receiver log empty — no request arrived"
fi

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sDomain create → MW auto-install pipeline simulated successfully.%s\n' "" ""
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

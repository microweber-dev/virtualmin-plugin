#!/usr/bin/env bash
# simulate-db-modes.sh
# Offline verification that Microweber installs work with BOTH
# database drivers we advertise in plugin/config.info:
#   - sqlite  (default)
#   - mysql
#
# Covers two layers:
#   1. install-microweber.sh forwards the `<db_driver>` positional
#      arg to `php artisan microweber:install --db-driver=...`
#      verbatim. The stub artisan captures its argv to a file so we
#      can assert exactly what the shared tree would receive.
#   2. feature_setup($d) propagates $mw_default_db_driver (from
#      plugin/config:`default_db_driver`) both into install script
#      argv AND into the notify_laravel_dashboard("installed")
#      webhook payload. We boot the plugin lib + hook file under
#      stubs and run it end-to-end for each driver.
#
# Designed to run as root inside a throwaway container.
#
# Usage:
#   sudo ./scripts/simulate-db-modes.sh

set -euo pipefail

[[ $EUID -eq 0 ]] || { echo "Must run as root" >&2; exit 1; }

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TEST_DOMAIN="vibecode.takebesthosting.local"
TEST_USER="mwsim"
TEST_GROUP="mwsim"
TEST_HOME="/home/$TEST_USER"
TEST_INSTALL="$TEST_HOME/microweber"
TEST_SHARED="/tmp/mw-shared-stub"
ARTISAN_ARGV_LOG="/tmp/mw-artisan-argv.log"
WEBHOOK_PORT=18446
WEBHOOK_LOG="/tmp/mw-webhook-dbmodes.log"

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED" "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE" "$C_RESET" "$*"; }

cleanup() {
    [[ -n "${WEBHOOK_PID:-}" ]] && kill "$WEBHOOK_PID" 2>/dev/null || true
    rm -rf "$TEST_HOME" "$TEST_SHARED" "${STUB_DIR:-}" \
           "$ARTISAN_ARGV_LOG" "$WEBHOOK_LOG" /tmp/mw-dbmodes-config
    userdel  "$TEST_USER"  2>/dev/null || true
    groupdel "$TEST_GROUP" 2>/dev/null || true
}
trap cleanup EXIT

# ---------------------------------------------------------------
# Fresh fake domain + shared tree (stub artisan logs its argv)
# ---------------------------------------------------------------
reset_world() {
    rm -rf "$TEST_HOME" "$ARTISAN_ARGV_LOG" "$WEBHOOK_LOG"
    # Tear down cleanly before re-creating, so each round starts
    # from a known state (userdel on Ubuntu leaves the group behind).
    userdel   "$TEST_USER"  2>/dev/null || true
    groupdel  "$TEST_GROUP" 2>/dev/null || true
    groupadd  "$TEST_GROUP"
    useradd   -m -d "$TEST_HOME" -g "$TEST_GROUP" -s /bin/bash "$TEST_USER"

    mkdir -p "$TEST_HOME/public_html"
    chown -R "$TEST_USER:$TEST_GROUP" "$TEST_HOME"
}

build_stub_shared() {
    rm -rf "$TEST_SHARED"
    mkdir -p "$TEST_SHARED/bootstrap" \
             "$TEST_SHARED/public"    \
             "$TEST_SHARED/config"    \
             "$TEST_SHARED/userfiles/templates" \
             "$TEST_SHARED/userfiles/modules"   \
             "$TEST_SHARED/userfiles/media"
    echo '<?php /* stub bootstrap app.php */' > "$TEST_SHARED/bootstrap/app.php"
    echo '<?php /* stub public index.php */'  > "$TEST_SHARED/public/index.php"
    echo '<?php return [];'                   > "$TEST_SHARED/config/app.php"
    cat >"$TEST_SHARED/artisan" <<PHP
#!/usr/bin/env php
<?php
// Stub artisan that records its argv to a file so the test can
// assert exactly what feature_setup/install-microweber.sh sent.
\$fp = fopen('$ARTISAN_ARGV_LOG', 'a');
fwrite(\$fp, implode(' ', \$argv) . "\n");
fclose(\$fp);

\$cmd = \$argv[1] ?? '?';
if (\$cmd !== 'microweber:install') { exit(0); }

\$opts = [];
foreach (array_slice(\$argv, 2) as \$a) {
    if (preg_match('/^--([^=]+)=(.*)\$/', \$a, \$m)) \$opts[\$m[1]] = \$m[2];
    else \$opts[ltrim(\$a, '-')] = true;
}
\$path = \$opts['path'] ?? null;
if (!\$path) { exit(1); }

mkdir(\$path . '/public', 0755, true);
mkdir(\$path . '/storage', 0755, true);
mkdir(\$path . '/config', 0755, true);
file_put_contents(\$path . '/public/index.php',  "<?php // stub\n");
file_put_contents(\$path . '/config/microweber.php', "<?php // stub\n");
exit(0);
PHP
    chmod +x "$TEST_SHARED/artisan"
}

# ---------------------------------------------------------------
# 1. install-microweber.sh direct invocation with --db-driver=sqlite
# ---------------------------------------------------------------
step "install-microweber.sh — db_driver=sqlite"
reset_world
build_stub_shared
PHP_BIN="$(command -v php)"

"$REPO_ROOT/plugin/scripts/install-microweber.sh" \
    "$TEST_INSTALL" "$TEST_SHARED" "$TEST_HOME/public_html" \
    "$TEST_USER" "$TEST_GROUP" "$PHP_BIN" "$TEST_DOMAIN" \
    symlink sqlite >/tmp/mw-install.log 2>&1 || {
        cat /tmp/mw-install.log | sed 's/^/    /'
        fail "install script failed for sqlite"
    }
rm -f /tmp/mw-install.log

if grep -q "microweber:install.*--db-driver=sqlite" "$ARTISAN_ARGV_LOG"; then
    ok "artisan received --db-driver=sqlite"
else
    cat "$ARTISAN_ARGV_LOG" | sed 's/^/    /'
    fail "artisan did NOT receive --db-driver=sqlite"
fi

# ---------------------------------------------------------------
# 2. install-microweber.sh direct invocation with --db-driver=mysql
# ---------------------------------------------------------------
step "install-microweber.sh — db_driver=mysql"
reset_world
build_stub_shared

"$REPO_ROOT/plugin/scripts/install-microweber.sh" \
    "$TEST_INSTALL" "$TEST_SHARED" "$TEST_HOME/public_html" \
    "$TEST_USER" "$TEST_GROUP" "$PHP_BIN" "$TEST_DOMAIN" \
    symlink mysql >/tmp/mw-install.log 2>&1 || {
        cat /tmp/mw-install.log | sed 's/^/    /'
        fail "install script failed for mysql"
    }
rm -f /tmp/mw-install.log

if grep -q "microweber:install.*--db-driver=mysql" "$ARTISAN_ARGV_LOG"; then
    ok "artisan received --db-driver=mysql"
else
    cat "$ARTISAN_ARGV_LOG" | sed 's/^/    /'
    fail "artisan did NOT receive --db-driver=mysql"
fi

# ---------------------------------------------------------------
# 3. Perl-hook path — feature_setup($d) with mw_default_db_driver
#    set to each driver. Assert BOTH the install-microweber.sh
#    argv AND the webhook body carry the right value.
# ---------------------------------------------------------------
STUB_DIR=$(mktemp -d /tmp/mw-perl-stub-XXXXXX)
cat >"$STUB_DIR/WebminCore.pm" <<'PERL'
package WebminCore;
use IO::Socket::INET;

sub import {
    my $caller = caller;
    no strict 'refs';
    for my $sym (qw(init_config foreign_require foreign_check
                    foreign_call html_escape ui_print_header
                    ui_print_footer ui_hr ui_alert_box has_command
                    webmin_log http_download)) {
        *{"${caller}::${sym}"} = sub { 1 };
    }
    *{"${caller}::urlize"} = sub { return $_[0]; };
    *{"${caller}::make_dir"} = sub { my ($d, $mode) = @_; mkdir $d, $mode // 0755; 1; };
    *{"${caller}::backquote_logged"} = sub {
        my ($cmd) = @_;
        my $out = `$cmd 2>&1`;
        return $out;
    };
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
    for my $h (@{$headers || []}) { $req .= "$h->[0]: $h->[1]\r\n"; }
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
our $first_print  = sub { print @_, "\n"; };
our $second_print = sub { print @_, "\n"; };
1;
PERL

start_webhook_listener() {
    rm -f "$WEBHOOK_LOG"
    perl - "$WEBHOOK_PORT" "$WEBHOOK_LOG" <<'PERL' &
use strict; use warnings;
use IO::Socket::INET;
my ($port, $log) = @ARGV;
my $srv = IO::Socket::INET->new(
    LocalPort => $port, Listen => 5, ReuseAddr => 1, Proto => 'tcp',
) or die "listen $port: $!";
while (my $c = $srv->accept) {
    my $headers = "";
    while (my $line = <$c>) { $headers .= $line; last if $line =~ /^\r?\n$/; }
    my $clen = 0;
    $clen = $1 if $headers =~ /Content-Length:\s*(\d+)/i;
    my $body = "";
    read($c, $body, $clen) if $clen > 0;
    open my $fh, ">>", $log or die; print $fh $headers . $body; close $fh;
    print $c "HTTP/1.1 200 OK\r\nContent-Length: 2\r\nConnection: close\r\n\r\nok";
    close $c;
    last;
}
PERL
    WEBHOOK_PID=$!
    sleep 1
}

run_feature_setup_with_driver() {
    local driver="$1"
    perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e "
        use strict; use warnings;
        use virtual_server;
        our \$module_config_directory = '/tmp/mw-dbmodes-config';
        our \$module_root_directory   = '${REPO_ROOT}/plugin';
        our \$module_name             = 'virtualmin-microweber';
        our %config = (
            dashboard_url     => 'http://127.0.0.1:${WEBHOOK_PORT}',
            webhook_key       => 'dbmodes-test',
            webhook_path      => '/api/virtualmin/webhook',
            webhook_timeout   => 3,
            webhook_retries   => 0,
            shared_path       => '${TEST_SHARED}',
            default_install_type => 'symlink',
            default_db_driver => '${driver}',
        );
        our %text = ();
        do '$REPO_ROOT/plugin/virtualmin-microweber-lib.pl' or die \"load lib: \$@\";
        do '$REPO_ROOT/plugin/virtual_feature.pl'           or die \"load feature: \$@\";

        my \$d = {
            dom   => '${TEST_DOMAIN}',
            home  => '${TEST_HOME}',
            user  => '${TEST_USER}',
            group => '${TEST_GROUP}',
            id    => 'sim-1',
        };
        my \$rc = feature_setup(\$d);
        print \"rc=\$rc\n\";
    "
}

test_feature_setup_driver() {
    local driver="$1"
    step "feature_setup(\$d) with default_db_driver=${driver}"

    reset_world
    build_stub_shared
    mkdir -p /tmp/mw-dbmodes-config
    start_webhook_listener

    out=$(run_feature_setup_with_driver "$driver" 2>/tmp/mw-feature.log) || {
        cat /tmp/mw-feature.log | sed 's/^/    /'
        fail "feature_setup threw for ${driver}"
        return
    }
    rm -f /tmp/mw-feature.log

    if grep -q '^rc=1' <<<"$out"; then
        ok "feature_setup returned 1 (${driver})"
    else
        printf '%s\n' "$out" | sed 's/^/    /'
        fail "feature_setup did not return 1 (${driver})"
    fi

    # install-microweber.sh must have forwarded --db-driver=$driver
    if grep -q "microweber:install.*--db-driver=${driver}" "$ARTISAN_ARGV_LOG"; then
        ok "artisan got --db-driver=${driver} (feature_setup forwarded it)"
    else
        cat "$ARTISAN_ARGV_LOG" | sed 's/^/    /'
        fail "artisan did NOT get --db-driver=${driver}"
    fi

    # Give listener a moment to flush
    sleep 1
    if [[ -s "$WEBHOOK_LOG" ]]; then
        ok "webhook arrived"
        if grep -q "\"db_driver\":\"${driver}\"" "$WEBHOOK_LOG"; then
            ok "webhook body has \"db_driver\":\"${driver}\""
        else
            head -c 400 "$WEBHOOK_LOG" | sed 's/^/    /'
            fail "webhook body missing db_driver=${driver}"
        fi
        if grep -q "\"install_type\":\"symlink\"" "$WEBHOOK_LOG"; then
            ok "webhook body has \"install_type\":\"symlink\""
        else
            fail "webhook body missing install_type=symlink"
        fi
    else
        fail "webhook receiver log empty for ${driver}"
    fi
}

test_feature_setup_driver "sqlite"
test_feature_setup_driver "mysql"

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sBoth sqlite and mysql database modes verified.%s\n' "" ""
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

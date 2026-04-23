#!/usr/bin/env bash
# simulate-install-types.sh
# Offline verification that Microweber installs work with BOTH
# install types advertised in plugin/config.info:
#   - symlink     (default — MW shared source symlinked in, per-site
#                  storage/config owned by the domain user)
#   - standalone  (full copy of the MW tree per site)
#
# The real behavioural difference lives in the shared tree's
# `microweber:install` artisan command. What we CAN verify offline
# is that the plugin correctly forwards the configured install_type
# through every hop:
#   install-microweber.sh  →  artisan --type=<install_type>
#   feature_setup($d)      →  install-microweber.sh argv
#                           + webhook body carries install_type=<...>
#
# Designed to run as root inside a throwaway container.
#
# Usage:
#   sudo ./scripts/simulate-install-types.sh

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
WEBHOOK_PORT=18447
WEBHOOK_LOG="/tmp/mw-webhook-types.log"

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED" "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE" "$C_RESET" "$*"; }

cleanup() {
    [[ -n "${WEBHOOK_PID:-}" ]] && kill "$WEBHOOK_PID" 2>/dev/null || true
    rm -rf "$TEST_HOME" "$TEST_SHARED" "${STUB_DIR:-}" \
           "$ARTISAN_ARGV_LOG" "$WEBHOOK_LOG" /tmp/mw-types-config
    userdel  "$TEST_USER"  2>/dev/null || true
    groupdel "$TEST_GROUP" 2>/dev/null || true
}
trap cleanup EXIT

reset_world() {
    rm -rf "$TEST_HOME" "$ARTISAN_ARGV_LOG" "$WEBHOOK_LOG"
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
    # install-microweber.sh copies bootstrap/app.php + public/index.php
    # into the per-domain tree as real files, and cp -a's config/ for
    # per-site writability (see the big comment in install-microweber.sh
    # about __DIR__ / base_path / config rewrites). These stubs satisfy
    # those cp steps.
    echo '<?php /* stub bootstrap app.php */' > "$TEST_SHARED/bootstrap/app.php"
    echo '<?php /* stub public index.php */'  > "$TEST_SHARED/public/index.php"
    echo '<?php return [];'                   > "$TEST_SHARED/config/app.php"
    cat >"$TEST_SHARED/artisan" <<PHP
#!/usr/bin/env php
<?php
\$fp = fopen('$ARTISAN_ARGV_LOG', 'a');
fwrite(\$fp, implode(' ', \$argv) . "\n");
fclose(\$fp);
\$cmd = \$argv[1] ?? '?';
if (\$cmd !== 'microweber:install') { exit(0); }
\$opts = [];
foreach (array_slice(\$argv, 2) as \$a) {
    if (preg_match('/^--([^=]+)=(.*)\$/', \$a, \$m)) \$opts[\$m[1]] = \$m[2];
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
# 1. install-microweber.sh direct invocation — both install types
# ---------------------------------------------------------------
for t in symlink standalone; do
    step "install-microweber.sh — install_type=${t}"
    reset_world
    build_stub_shared
    PHP_BIN="$(command -v php)"

    "$REPO_ROOT/plugin/scripts/install-microweber.sh" \
        "$TEST_INSTALL" "$TEST_SHARED" "$TEST_HOME/public_html" \
        "$TEST_USER" "$TEST_GROUP" "$PHP_BIN" "$TEST_DOMAIN" \
        "$t" sqlite >/tmp/mw-install.log 2>&1 || {
            cat /tmp/mw-install.log | sed 's/^/    /'
            fail "install script failed for ${t}"
            continue
        }
    rm -f /tmp/mw-install.log

    # The real microweber:install command takes no --type flag;
    # install-microweber.sh controls symlink-vs-standalone at the
    # filesystem layout stage BEFORE invoking artisan. Check the
    # layout: symlink type leaves $INSTALL_PATH/artisan as a symlink
    # into the shared tree, standalone type makes it a real file.
    if [[ "$t" == "symlink" ]]; then
        if [[ -L "$TEST_INSTALL/artisan" ]]; then
            ok "symlink install: \$INSTALL_PATH/artisan is a symlink into the shared tree"
        else
            fail "symlink install: expected \$INSTALL_PATH/artisan to be a symlink"
        fi
    else
        if [[ -f "$TEST_INSTALL/artisan" && ! -L "$TEST_INSTALL/artisan" ]]; then
            ok "standalone install: \$INSTALL_PATH/artisan is a real file (full copy)"
        else
            fail "standalone install: expected \$INSTALL_PATH/artisan to be a real file"
        fi
    fi
done

# ---------------------------------------------------------------
# 2. feature_setup($d) — verify install_type flows through both
#    install-microweber.sh argv AND the webhook payload.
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
    *{"${caller}::urlize"}   = sub { return $_[0]; };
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

run_feature_setup_with_type() {
    local type="$1"
    perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e "
        use strict; use warnings;
        use virtual_server;
        our \$module_config_directory = '/tmp/mw-types-config';
        our \$module_root_directory   = '${REPO_ROOT}/plugin';
        our \$module_name             = 'virtualmin-microweber';
        our %config = (
            dashboard_url        => 'http://127.0.0.1:${WEBHOOK_PORT}',
            webhook_key          => 'types-test',
            webhook_path         => '/api/virtualmin/webhook',
            webhook_timeout      => 3,
            webhook_retries      => 0,
            shared_path          => '${TEST_SHARED}',
            default_install_type => '${type}',
            default_db_driver    => 'sqlite',
        );
        our %text = ();
        do '$REPO_ROOT/plugin/virtualmin-microweber-lib.pl' or die \"load lib: \$@\";
        do '$REPO_ROOT/plugin/virtual_feature.pl'           or die \"load feature: \$@\";
        my \$d = {
            dom => '${TEST_DOMAIN}', home => '${TEST_HOME}',
            user => '${TEST_USER}', group => '${TEST_GROUP}', id => 'sim-1',
        };
        my \$rc = feature_setup(\$d);
        print \"rc=\$rc\n\";
    "
}

test_feature_setup_type() {
    local type="$1"
    step "feature_setup(\$d) with default_install_type=${type}"

    reset_world
    build_stub_shared
    mkdir -p /tmp/mw-types-config
    start_webhook_listener

    out=$(run_feature_setup_with_type "$type" 2>/tmp/mw-feature.log) || {
        cat /tmp/mw-feature.log | sed 's/^/    /'
        fail "feature_setup threw for ${type}"
        return
    }
    rm -f /tmp/mw-feature.log

    if grep -q '^rc=1' <<<"$out"; then
        ok "feature_setup returned 1 (${type})"
    else
        printf '%s\n' "$out" | sed 's/^/    /'
        fail "feature_setup did not return 1 (${type})"
    fi

    # Same story as step 1: microweber:install has no --type flag;
    # filesystem layout is the contract. Assert it.
    if [[ "$type" == "symlink" ]]; then
        if [[ -L "$TEST_INSTALL/artisan" ]]; then
            ok "symlink install-type → artisan is a symlink into the shared tree"
        else
            fail "symlink install-type: \$INSTALL_PATH/artisan is not a symlink"
        fi
    else
        if [[ -f "$TEST_INSTALL/artisan" && ! -L "$TEST_INSTALL/artisan" ]]; then
            ok "standalone install-type → artisan is a real copy (full tree)"
        else
            fail "standalone install-type: \$INSTALL_PATH/artisan is not a real file"
        fi
    fi

    sleep 1
    if [[ -s "$WEBHOOK_LOG" ]]; then
        ok "webhook arrived"
        if grep -q "\"install_type\":\"${type}\"" "$WEBHOOK_LOG"; then
            ok "webhook body has \"install_type\":\"${type}\""
        else
            head -c 400 "$WEBHOOK_LOG" | sed 's/^/    /'
            fail "webhook body missing install_type=${type}"
        fi
    else
        fail "webhook receiver log empty for ${type}"
    fi
}

test_feature_setup_type "symlink"
test_feature_setup_type "standalone"

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sBoth symlink and standalone install types verified.%s\n' "" ""
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

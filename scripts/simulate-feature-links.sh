#!/usr/bin/env bash
# simulate-feature-links.sh
# Offline simulation of the `feature_links($d)` Virtualmin hook —
# the hook that renders the per-domain menu items ("Manage
# Microweber", "Open Microweber Admin") on the virtual server
# page when the Microweber feature is enabled.
#
# What it exercises:
#   1. Not-installed case — is_mw_installed($d) = 0 → feature_links
#      returns an empty list, so Virtualmin renders nothing for
#      domains that don't have Microweber.
#   2. Installed case — creates a fake install tree with
#      `config/microweber.php` so is_mw_installed($d) = 1, then
#      checks that feature_links returns TWO links with the right
#      shape:
#        - mod = 'virtualmin-microweber'
#        - cat = 'services'
#        - target = '_blank'
#        - "Manage" link points at ${mw_dashboard_url}/domain/<dom>
#        - "Admin"  link points at https://<dom>/admin
#
# Designed to run as root inside a throwaway container (needs to
# create a unix user + write under /home/).
#
# Usage:
#   sudo ./scripts/simulate-feature-links.sh

set -euo pipefail

[[ $EUID -eq 0 ]] || { echo "Must run as root" >&2; exit 1; }

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TEST_DOMAIN="vibecode.takebesthosting.local"
TEST_USER="mwsim"
TEST_GROUP="mwsim"
TEST_HOME="/home/$TEST_USER"
TEST_INSTALL="$TEST_HOME/microweber"
DASHBOARD_URL="https://dashboard.example.com:8443"

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED" "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE" "$C_RESET" "$*"; }

cleanup() {
    rm -rf "$TEST_HOME" "${STUB_DIR:-}" /tmp/mw-links-*.log
    userdel "$TEST_USER" 2>/dev/null || true
}
trap cleanup EXIT

# ---------------------------------------------------------------
# Stub the Webmin-side Perl runtime the lib + hook file need.
# `urlize` just needs to be defined; we don't want URL-encoding to
# change the test asserts, so make it return its input unchanged.
# ---------------------------------------------------------------
STUB_DIR=$(mktemp -d /tmp/mw-perl-stub-XXXXXX)
cat >"$STUB_DIR/WebminCore.pm" <<'PERL'
package WebminCore;

sub import {
    my $caller = caller;
    no strict 'refs';
    for my $sym (qw(init_config foreign_require foreign_check
                    foreign_call html_escape ui_print_header
                    ui_print_footer ui_hr ui_alert_box make_dir
                    backquote_logged has_command webmin_log
                    http_download http_post parse_http_url)) {
        *{"${caller}::${sym}"} = sub { 1 };
    }
    # urlize — identity for testing so asserts can compare plain
    # domains without URL-escaping rules.
    *{"${caller}::urlize"} = sub { return $_[0]; };
}
1;
PERL
cat >"$STUB_DIR/virtual_server.pm" <<'PERL'
package virtual_server;
sub first_print  { print "@_\n"; }
sub second_print { print "@_\n"; }
1;
PERL

# ---------------------------------------------------------------
# Helper: run feature_links against a freshly-prepared $d, dump the
# return list as JSON-ish KV so shell can grep.
# ---------------------------------------------------------------
run_feature_links() {
    perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e "
        use strict; use warnings;
        use virtual_server;

        our \$module_config_directory = '/tmp/mw-links-config';
        our \$module_name             = 'virtualmin-microweber';
        our %config = (
            dashboard_url => '${DASHBOARD_URL}',
        );
        our %text = ();

        do '$REPO_ROOT/plugin/virtualmin-microweber-lib.pl'
            or die \"load lib: \$@\";
        do '$REPO_ROOT/plugin/virtual_feature.pl'
            or die \"load feature: \$@\";

        my \$d = {
            dom  => '${TEST_DOMAIN}',
            home => '${TEST_HOME}',
            user => '${TEST_USER}',
            id   => 'sim-1',
        };

        my @links = feature_links(\$d);
        print scalar(@links), \"\n\";
        for my \$l (@links) {
            print
                'mod='    . (\$l->{mod}    // '') . \"\\n\",
                'desc='   . (\$l->{desc}   // '') . \"\\n\",
                'url='    . (\$l->{url}    // '') . \"\\n\",
                'cat='    . (\$l->{cat}    // '') . \"\\n\",
                'target=' . (\$l->{target} // '') . \"\\n\",
                '---' . \"\\n\";
        }
    "
}

# ---------------------------------------------------------------
# 1. Provision the fake domain (no MW install yet)
# ---------------------------------------------------------------
step "Provision fake domain with NO Microweber install"
groupadd "$TEST_GROUP" 2>/dev/null || true
useradd -m -d "$TEST_HOME" -g "$TEST_GROUP" -s /bin/bash "$TEST_USER" 2>/dev/null || true
mkdir -p "$TEST_HOME/public_html"
chown -R "$TEST_USER:$TEST_GROUP" "$TEST_HOME"
ok "user + home created, no microweber/ present"

# ---------------------------------------------------------------
# 2. feature_links when MW is NOT installed yet
#    Virtualmin only calls feature_links for domains where the
#    feature is enabled, so the hook ALWAYS returns at least a
#    Manage Microweber link (pointing at the dashboard) and a
#    "Microweber install status" fallback pointing at the plugin
#    module page — that lets the operator retry a failed install
#    without hunting through Webmin's Webmin Modules menu.
# ---------------------------------------------------------------
step "feature_links with Microweber NOT installed"
out=$(run_feature_links 2>/tmp/mw-links-err.log) || {
    cat /tmp/mw-links-err.log | sed 's/^/    /'
    fail "feature_links threw"
    exit 1
}
count=$(printf '%s\n' "$out" | head -1)
if [[ "$count" == "2" ]]; then
    ok "feature_links returned 2 items (Manage + install-status fallback)"
else
    printf '%s\n' "$out" | sed 's/^/    /'
    fail "expected 2 items, got ${count}"
fi

# Block 2 (install-status) must point at the plugin's own CGI page.
pre_block2=$(printf '%s\n' "$out" | awk 'BEGIN{n=0} /^---$/{n++; next} n==1 {print}')
grep -qx 'url=/virtualmin-microweber/' <<<"$pre_block2" \
    && ok "fallback link url=/virtualmin-microweber/" \
    || fail "fallback link url wrong: $(grep '^url=' <<<"$pre_block2")"
grep -qE '^desc=(Microweber install status|link_status)' <<<"$pre_block2" \
    && ok "fallback link desc looks right" \
    || fail "fallback link desc wrong: $(grep '^desc=' <<<"$pre_block2")"

# ---------------------------------------------------------------
# 3. Lay down the MW install tree so is_mw_installed($d) = 1
# ---------------------------------------------------------------
step "Install fake Microweber + rerun feature_links"
mkdir -p "$TEST_INSTALL/config" "$TEST_INSTALL/public"
echo '<?php return [];' > "$TEST_INSTALL/config/microweber.php"
chown -R "$TEST_USER:$TEST_GROUP" "$TEST_INSTALL"
ok "config/microweber.php present → is_mw_installed=1"

out=$(run_feature_links 2>/tmp/mw-links-err.log) || {
    cat /tmp/mw-links-err.log | sed 's/^/    /'
    fail "feature_links threw"
    exit 1
}
count=$(printf '%s\n' "$out" | head -1)
if [[ "$count" == "2" ]]; then
    ok "feature_links returned 2 items"
else
    printf '%s\n' "$out" | sed 's/^/    /'
    fail "expected 2 items, got ${count}"
fi

# ---------------------------------------------------------------
# 4. Per-link field assertions
# ---------------------------------------------------------------
step "Link 1: Manage Microweber (dashboard)"
block1=$(printf '%s\n' "$out" | awk 'BEGIN{n=0} /^---$/{n++; next} n==0 && NR>1 {print}')
grep -qx 'mod=virtualmin-microweber' <<<"$block1"     && ok "mod=virtualmin-microweber"     || fail "link1 wrong mod"
grep -qx 'cat=services' <<<"$block1"                  && ok "cat=services"                  || fail "link1 wrong cat"
grep -qx 'target=_blank' <<<"$block1"                 && ok "target=_blank"                 || fail "link1 wrong target"
grep -qE '^desc=(Microweber CMS Manager|link_manage)' <<<"$block1" \
    && ok "desc looks right" \
    || fail "link1 desc wrong: $(grep '^desc=' <<<"$block1")"
expected_url="${DASHBOARD_URL}/domain/${TEST_DOMAIN}"
grep -qx "url=${expected_url}" <<<"$block1" \
    && ok "url=${expected_url}" \
    || fail "link1 url wrong: $(grep '^url=' <<<"$block1")"

step "Link 2: Open Microweber Admin (domain /admin)"
block2=$(printf '%s\n' "$out" | awk 'BEGIN{n=0} /^---$/{n++; next} n==1 {print}')
grep -qx 'mod=virtualmin-microweber' <<<"$block2"     && ok "mod=virtualmin-microweber"     || fail "link2 wrong mod"
grep -qx 'cat=services' <<<"$block2"                  && ok "cat=services"                  || fail "link2 wrong cat"
grep -qx 'target=_blank' <<<"$block2"                 && ok "target=_blank"                 || fail "link2 wrong target"
grep -qE '^desc=(Open Microweber Admin|link_admin)' <<<"$block2" \
    && ok "desc looks right" \
    || fail "link2 desc wrong: $(grep '^desc=' <<<"$block2")"
grep -qx "url=https://${TEST_DOMAIN}/admin" <<<"$block2" \
    && ok "url=https://${TEST_DOMAIN}/admin" \
    || fail "link2 url wrong: $(grep '^url=' <<<"$block2")"

# ---------------------------------------------------------------
# 5. settings_links — Virtualmin's system-settings / sidebar hook.
#    Virtualmin calls this on every registered plugin to populate
#    get_all_global_links. We ship two entries: the plugin's index
#    CGI (/virtualmin-microweber/) and a shortcut to the Laravel
#    dashboard at the configured `dashboard_url`. If either
#    regresses, this step catches it before the sidebar goes blank.
# ---------------------------------------------------------------
step "settings_links renders system-settings entries"
sl_out=$(perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e "
    use strict; use warnings;
    use virtual_server;
    our \$module_config_directory = '/tmp/mw-links-config';
    our \$module_name             = 'virtualmin-microweber';
    our %config = (dashboard_url => '${DASHBOARD_URL}');
    our %text   = ();
    do '$REPO_ROOT/plugin/virtualmin-microweber-lib.pl' or die \"load lib: \$@\";
    do '$REPO_ROOT/plugin/virtual_feature.pl' or die \"load feat: \$@\";
    my @sl = settings_links();
    print scalar(@sl), \"\n\";
    for my \$l (@sl) {
        print \"--- link=\$l->{link} title=\$l->{title} icon=\$l->{icon} cat=\$l->{cat}\n\";
    }
" 2>&1)
count=$(printf '%s\n' "$sl_out" | head -1)
if [[ "$count" == "1" ]]; then
    ok "settings_links returned 1 server-relative entry"
else
    printf '%s\n' "$sl_out" | sed 's/^/    /'
    fail "expected 1 entry, got: ${count}"
fi

# Only server-relative URLs are supported — Virtualmin's
# get_all_global_links prefixes non-"/" links with /virtual-server/,
# which mangles fully-qualified URLs like https://localhost:8443/admin.
# The plugin ships a single entry pointing at its own Webmin module
# page; index.cgi there has an "Open Dashboard" button for the
# external dashboard URL.
if grep -qF 'link=/virtualmin-microweber/' <<<"$sl_out"; then
    ok "entry points at /virtualmin-microweber/ (server-relative)"
else
    fail "entry link wrong"
fi
grep -q 'cat=setting' <<<"$sl_out" && ok "entry has cat=setting (Virtualmin system-settings group)" \
                                    || fail "cat=setting missing"

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sfeature_links renders the expected menu.%s\n' "" ""
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

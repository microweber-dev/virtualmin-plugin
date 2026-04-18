#!/usr/bin/env bash
# simulate-backup-restore.sh
# Offline simulation of the feature_backup($d, $file) and
# feature_restore($d, $file) Virtualmin hooks. Runs without a real
# Virtualmin host so CI / a throwaway container can validate the
# tarball + ownership logic end-to-end.
#
# What it exercises:
#   1. Happy-path backup — a fake domain with an MW install
#      containing marker files. feature_backup must produce a
#      tarball, the tarball must contain `microweber/...` paths
#      (NOT absolute), and unpacking it must reproduce every
#      marker file byte-for-byte.
#   2. "Nothing to back up" — no microweber/ in the domain home.
#      feature_backup must still return 1 so Virtualmin doesn't
#      abort the domain backup.
#   3. Happy-path restore — wipe the install, call feature_restore
#      against the tarball, assert every marker file is back and
#      that ownership is reset to the domain unix user.
#   4. Restore failure — feed feature_restore an archive path that
#      doesn't exist, confirm it returns 0 and leaves the filesystem
#      untouched.
#
# Designed to run as root inside a throwaway container.
#
# Usage:
#   sudo ./scripts/simulate-backup-restore.sh

set -euo pipefail

[[ $EUID -eq 0 ]] || { echo "Must run as root" >&2; exit 1; }

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TEST_DOMAIN="vibecode.takebesthosting.local"
TEST_USER="mwsim"
TEST_GROUP="mwsim"
TEST_HOME="/home/$TEST_USER"
TEST_INSTALL="$TEST_HOME/microweber"
TEST_BACKUP="/tmp/mw-backup-$$.tar.gz"

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED" "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE" "$C_RESET" "$*"; }

cleanup() {
    rm -rf "$TEST_HOME" "$TEST_BACKUP" "${STUB_DIR:-}"
    userdel "$TEST_USER" 2>/dev/null || true
    groupdel "$TEST_GROUP" 2>/dev/null || true
}
trap cleanup EXIT

# ---------------------------------------------------------------
# Helpers: WebminCore stub with a real `backquote_logged` that runs
# the shell command so the tar actually fires.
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
                    has_command webmin_log
                    http_download http_post parse_http_url)) {
        *{"${caller}::${sym}"} = sub { 1 };
    }
    *{"${caller}::urlize"} = sub { return $_[0]; };

    # Real shell-runner for backup + restore. Captures combined
    # output and preserves $? so feature_backup/restore can check it.
    *{"${caller}::backquote_logged"} = sub {
        my ($cmd) = @_;
        my $out = `$cmd 2>&1`;
        return $out;
    };
}
1;
PERL
cat >"$STUB_DIR/virtual_server.pm" <<'PERL'
package virtual_server;
# feature_backup / feature_restore dereference these as coderefs
# (&$virtual_server::first_print(...)) so they must be scalars
# holding sub refs, not plain package subs.
our $first_print  = sub { print @_, "\n"; };
our $second_print = sub { print @_, "\n"; };
1;
PERL

# ---------------------------------------------------------------
# run_feature_hook <hook> <file>
#   hook  = feature_backup | feature_restore
#   file  = path to the tarball argument
# Prints the hook's return value on stdout.
# ---------------------------------------------------------------
run_feature_hook() {
    local hook="$1" file="$2"
    perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e "
        use strict; use warnings;
        use virtual_server;
        our \$module_config_directory = '/tmp/mw-bk-config';
        our \$module_name             = 'virtualmin-microweber';
        our %config = ();
        our %text = ();
        do '$REPO_ROOT/plugin/virtualmin-microweber-lib.pl'
            or die \"load lib: \$@\";
        do '$REPO_ROOT/plugin/virtual_feature.pl'
            or die \"load feature: \$@\";

        my \$d = {
            dom  => '${TEST_DOMAIN}',
            home => '${TEST_HOME}',
            user => '${TEST_USER}',
            group => '${TEST_GROUP}',
            id   => 'sim-1',
        };

        my \$rc = ${hook}(\$d, '${file}');
        print \"rc=\$rc\n\";
    "
}

# ---------------------------------------------------------------
# 1. Provision the fake domain + MW install with marker files
# ---------------------------------------------------------------
step "Provision fake domain + MW install with marker content"
groupadd "$TEST_GROUP" 2>/dev/null || true
useradd -m -d "$TEST_HOME" -g "$TEST_GROUP" -s /bin/bash "$TEST_USER" 2>/dev/null || true

mkdir -p "$TEST_INSTALL/config" "$TEST_INSTALL/public" \
         "$TEST_INSTALL/storage/framework"
echo '<?php return ["key" => "marker"];' > "$TEST_INSTALL/config/microweber.php"
echo '<?php // mw public stub'            > "$TEST_INSTALL/public/index.php"
echo 'marker-storage'                     > "$TEST_INSTALL/storage/framework/marker.txt"
# Record the checksum so we can verify bit-for-bit after restore.
(cd "$TEST_INSTALL" && find . -type f -exec sha256sum {} +) \
    | sort > /tmp/mw-install.sha256.before

chown -R "$TEST_USER:$TEST_GROUP" "$TEST_HOME"
ok "install has $(find "$TEST_INSTALL" -type f | wc -l) files"

# ---------------------------------------------------------------
# 2. feature_backup — produces a well-formed tarball
# ---------------------------------------------------------------
step "feature_backup produces a tarball"
rm -f "$TEST_BACKUP"
out=$(run_feature_hook feature_backup "$TEST_BACKUP" 2>/tmp/mw-backup.log) || {
    cat /tmp/mw-backup.log | sed 's/^/    /'
    fail "feature_backup threw"
}
rm -f /tmp/mw-backup.log

if grep -q '^rc=1' <<<"$out"; then
    ok "feature_backup returned 1"
else
    printf '%s\n' "$out" | sed 's/^/    /'
    fail "feature_backup did not return 1"
fi

if [[ -s "$TEST_BACKUP" ]]; then
    ok "tarball file produced ($(stat -c%s "$TEST_BACKUP") bytes)"
else
    fail "tarball missing or empty"
fi

# Tarball paths must be relative (microweber/...) not absolute.
if tar tzf "$TEST_BACKUP" 2>/dev/null | head -3 | grep -qE '^microweber/'; then
    ok "tarball entries are relative (microweber/...)"
else
    tar tzf "$TEST_BACKUP" 2>/dev/null | head -5 | sed 's/^/    /'
    fail "tarball entries are not rooted at microweber/"
fi

for f in microweber/config/microweber.php microweber/public/index.php \
         microweber/storage/framework/marker.txt; do
    if tar tzf "$TEST_BACKUP" 2>/dev/null | grep -qx "$f"; then
        ok "tarball contains $f"
    else
        fail "tarball missing $f"
    fi
done

# ---------------------------------------------------------------
# 3. feature_backup with NO install — graceful "nothing to do"
# ---------------------------------------------------------------
step "feature_backup with no install present"
saved_install=$(mktemp -d /tmp/saved-install-XXXXXX)
mv "$TEST_INSTALL" "$saved_install/microweber"
no_install_backup="/tmp/mw-backup-none-$$.tar.gz"
rm -f "$no_install_backup"

out=$(run_feature_hook feature_backup "$no_install_backup" 2>/tmp/mw-backup.log) || {
    cat /tmp/mw-backup.log | sed 's/^/    /'
    fail "feature_backup threw on no-install path"
}
rm -f /tmp/mw-backup.log

if grep -q '^rc=1' <<<"$out"; then
    ok "feature_backup returned 1 (nothing to do is OK)"
else
    fail "feature_backup should still return 1 when no install present"
fi
rm -f "$no_install_backup"
# Restore install for next steps
mv "$saved_install/microweber" "$TEST_INSTALL"
rm -rf "$saved_install"

# ---------------------------------------------------------------
# 4. feature_restore — wipes + restores from the tarball
# ---------------------------------------------------------------
step "feature_restore reproduces the install"
rm -rf "$TEST_INSTALL"
[[ ! -e "$TEST_INSTALL" ]] && ok "install wiped pre-restore" \
                           || fail "could not wipe install"

out=$(run_feature_hook feature_restore "$TEST_BACKUP" 2>/tmp/mw-restore.log) || {
    cat /tmp/mw-restore.log | sed 's/^/    /'
    fail "feature_restore threw"
}
rm -f /tmp/mw-restore.log

if grep -q '^rc=1' <<<"$out"; then
    ok "feature_restore returned 1"
else
    printf '%s\n' "$out" | sed 's/^/    /'
    fail "feature_restore did not return 1"
fi

[[ -d "$TEST_INSTALL" ]] && ok "install dir re-created" \
                         || fail "install dir not re-created"

# Byte-for-byte content verification
(cd "$TEST_INSTALL" && find . -type f -exec sha256sum {} +) \
    | sort > /tmp/mw-install.sha256.after
if diff -q /tmp/mw-install.sha256.before /tmp/mw-install.sha256.after >/dev/null; then
    ok "all files restored byte-for-byte"
else
    diff /tmp/mw-install.sha256.before /tmp/mw-install.sha256.after \
        | sed 's/^/    /'
    fail "restored content differs from backup"
fi
rm -f /tmp/mw-install.sha256.before /tmp/mw-install.sha256.after

# Ownership must be back to the domain user after restore
owner=$(stat -c '%U' "$TEST_INSTALL")
[[ "$owner" == "$TEST_USER" ]] && ok "install owner restored to $owner" \
                               || fail "owner is $owner (expected $TEST_USER)"

# Spot-check a nested file too
nested_owner=$(stat -c '%U' "$TEST_INSTALL/storage/framework/marker.txt")
[[ "$nested_owner" == "$TEST_USER" ]] && ok "nested file owned by $nested_owner" \
                                      || fail "nested file owner is $nested_owner"

# ---------------------------------------------------------------
# 5. feature_restore with a missing archive — must fail cleanly
# ---------------------------------------------------------------
step "feature_restore with a missing archive"
snapshot_before=$(find "$TEST_INSTALL" -type f -printf '%p\n' | sort | md5sum | cut -d' ' -f1)
out=$(run_feature_hook feature_restore "/tmp/definitely-does-not-exist-$$" 2>/tmp/mw-restore.log) || {
    cat /tmp/mw-restore.log | sed 's/^/    /'
    fail "feature_restore threw on missing archive"
}
rm -f /tmp/mw-restore.log

if grep -q '^rc=0' <<<"$out"; then
    ok "feature_restore returned 0 for missing archive"
else
    fail "feature_restore should return 0 for missing archive"
fi

snapshot_after=$(find "$TEST_INSTALL" -type f -printf '%p\n' | sort | md5sum | cut -d' ' -f1)
if [[ "$snapshot_before" == "$snapshot_after" ]]; then
    ok "install filesystem unchanged by failed restore"
else
    fail "install filesystem changed despite failed restore"
fi

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sBackup + restore pipeline simulated successfully.%s\n' "" ""
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

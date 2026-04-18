#!/usr/bin/env bash
# simulate-template-defaults.sh
# Offline verification that per-plan Microweber defaults work:
#
#   - template_section()  returns ("web", "Microweber CMS") so the
#     settings render on Virtualmin → Server Templates → Website.
#   - template_input()    emits the 4 expected form field names
#     (install_type, db_driver, language, template).
#   - template_parse()    round-trips those form values back into
#     the template hash under the $module_name_$key convention.
#   - plan_setting($d,…) — the helper feature_setup() uses — reads
#     the template hash first, module config second, caller fallback
#     third. With an empty template hash and empty module config,
#     it must return the caller's explicit fallback.
#
# Designed to run as root inside a throwaway container. Uses the same
# WebminCore + virtual_server stubs as the other simulators so no
# live Virtualmin is required.
#
# Usage:
#   sudo ./scripts/simulate-template-defaults.sh

set -euo pipefail

[[ $EUID -eq 0 ]] || { echo "Must run as root" >&2; exit 1; }

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

fails=0
# shellcheck source=_lib_color.sh
source "$(dirname "${BASH_SOURCE[0]}")/_lib_color.sh"
ok()   { printf '  %s✓%s %s\n' "$C_GREEN" "$C_RESET" "$*"; }
fail() { printf '  %s✗%s %s\n' "$C_RED"   "$C_RESET" "$*"; fails=$((fails+1)); }
step() { printf '\n%s==%s %s\n' "$C_BLUE"  "$C_RESET" "$*"; }

STUB_DIR=$(mktemp -d /tmp/mw-tmpl-stub-XXXXXX)

cleanup() { rm -rf "$STUB_DIR" /tmp/mw-tmpl-cfg; }
trap cleanup EXIT

# ---------------------------------------------------------------
# Stubs: same shape as simulate-db-modes.sh
# ---------------------------------------------------------------
cat >"$STUB_DIR/WebminCore.pm" <<'PERL'
package WebminCore;
sub import {
    my $caller = caller;
    no strict 'refs';
    for my $sym (qw(init_config foreign_require foreign_check
                    foreign_call html_escape make_dir has_command
                    webmin_log ui_table_row ui_radio ui_textbox
                    http_download http_post parse_http_url
                    backquote_logged)) {
        *{"${caller}::${sym}"} = sub { @_ ? $_[0] : '' };
    }
    *{"${caller}::ui_table_row"} = sub {
        my ($label, $input) = @_;
        return "<tr><td>$label</td><td>$input</td></tr>";
    };
    *{"${caller}::ui_radio"} = sub {
        my ($name, $value, $opts) = @_;
        my $html = '';
        for my $o (@$opts) {
            my ($v, $l) = @$o;
            $html .= qq{<input type="radio" name="$name" value="$v"/> $l };
        }
        return $html;
    };
    *{"${caller}::ui_textbox"} = sub {
        my ($name, $value, $size) = @_;
        return qq{<input type="text" name="$name" value="$value" size="$size"/>};
    };
}
1;
PERL

cat >"$STUB_DIR/virtual_server.pm" <<'PERL'
package virtual_server;
our $first_print  = sub { print @_, "\n"; };
our $second_print = sub { print @_, "\n"; };
sub get_template {
    # Caller passes a template id; we return a hash the plan_setting
    # fallback should see. Two modes:
    #   id=EMPTY  → return a hash with NO plugin keys (fallback to
    #               module config / caller default)
    #   id=FULL   → return a hash with all four plugin keys set so
    #               plan_setting returns those values.
    my ($id) = @_;
    return {} if !defined($id) || $id eq 'EMPTY';
    return {
        'virtualmin-microweber_install_type' => 'standalone',
        'virtualmin-microweber_db_driver'    => 'mysql',
        'virtualmin-microweber_language'     => 'bg',
        'virtualmin-microweber_template'     => 'business',
    } if $id eq 'FULL';
    return {};
}
1;
PERL

mkdir -p /tmp/mw-tmpl-cfg
cat >/tmp/mw-tmpl-cfg/config <<EOF
dashboard_url=https://localhost:8443
shared_path=/usr/share/microweber/latest
default_install_type=symlink
default_db_driver=sqlite
default_language=en
default_template=default
EOF

# ---------------------------------------------------------------
# 1. template_section  + template_input render
# ---------------------------------------------------------------
step "template_section returns ('web', 'Microweber CMS')"
section_out=$(perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e '
    use strict; use warnings;
    use virtual_server;
    our $module_config_directory = "/tmp/mw-tmpl-cfg";
    our $module_name             = "virtualmin-microweber";
    our %config = (dashboard_url => "https://localhost:8443");
    our %text   = ();
    do "'"$REPO_ROOT"'/plugin/virtualmin-microweber-lib.pl" or die "load lib: $@";
    do "'"$REPO_ROOT"'/plugin/virtual_feature.pl" or die "load feat: $@";
    print join(",", template_section());
' 2>&1)
if grep -qF "web,Microweber CMS" <<<"$section_out"; then
    ok "section returns ('web', 'Microweber CMS')"
else
    fail "section returned: $section_out"
fi

step "template_input emits all 4 form field names"
fields_out=$(perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e '
    use strict; use warnings;
    use virtual_server;
    our $module_config_directory = "/tmp/mw-tmpl-cfg";
    our $module_name             = "virtualmin-microweber";
    our %config = (dashboard_url => "https://localhost:8443");
    our %text   = ();
    do "'"$REPO_ROOT"'/plugin/virtualmin-microweber-lib.pl" or die "load lib: $@";
    do "'"$REPO_ROOT"'/plugin/virtual_feature.pl" or die "load feat: $@";
    print template_input({ default => 1 });
' 2>&1)
for f in virtualmin_microweber_install_type virtualmin_microweber_db_driver \
         virtualmin_microweber_language virtualmin_microweber_template; do
    if grep -qF "name=\"$f\"" <<<"$fields_out"; then
        ok "field $f present"
    else
        fail "field $f missing from rendered form"
    fi
done

# ---------------------------------------------------------------
# 2. template_parse round-trips submitted values
# ---------------------------------------------------------------
step "template_parse round-trips 4 values into the template hash"
parse_out=$(perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e '
    use strict; use warnings;
    use virtual_server;
    our $module_config_directory = "/tmp/mw-tmpl-cfg";
    our $module_name             = "virtualmin-microweber";
    our %config = (dashboard_url => "https://localhost:8443");
    our %text   = ();
    do "'"$REPO_ROOT"'/plugin/virtualmin-microweber-lib.pl" or die "load lib: $@";
    do "'"$REPO_ROOT"'/plugin/virtual_feature.pl" or die "load feat: $@";
    my %in = (
        virtualmin_microweber_install_type => "standalone",
        virtualmin_microweber_db_driver    => "mysql",
        virtualmin_microweber_language     => "bg",
        virtualmin_microweber_template     => "business",
    );
    my $t = {};
    template_parse($t, \%in);
    for my $k (qw(install_type db_driver language template)) {
        print "$k=", $t->{"virtualmin-microweber_${k}"}, "\n";
    }
' 2>&1)
[[ "$parse_out" == *"install_type=standalone"* ]] && ok "install_type=standalone" || fail "install_type missing/wrong"
[[ "$parse_out" == *"db_driver=mysql"*        ]] && ok "db_driver=mysql"        || fail "db_driver missing/wrong"
[[ "$parse_out" == *"language=bg"*            ]] && ok "language=bg"            || fail "language missing/wrong"
[[ "$parse_out" == *"template=business"*      ]] && ok "template=business"      || fail "template missing/wrong"

# ---------------------------------------------------------------
# 3. plan_setting resolution ladder
# ---------------------------------------------------------------
step "plan_setting: template=FULL → template values win"
full_out=$(perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e '
    use strict; use warnings;
    use virtual_server;
    our $module_config_directory = "/tmp/mw-tmpl-cfg";
    our $module_name             = "virtualmin-microweber";
    our %config = (
        default_install_type => "symlink",
        default_db_driver    => "sqlite",
        default_language     => "en",
        default_template     => "default",
    );
    our %text = ();
    do "'"$REPO_ROOT"'/plugin/virtualmin-microweber-lib.pl" or die "load lib: $@";
    my $d = { dom => "x.example.com", user => "x", home => "/home/x",
              template => "FULL" };
    print "install_type=", plan_setting($d, "install_type", "zzz"), "\n";
    print "db_driver=",    plan_setting($d, "db_driver",    "zzz"), "\n";
    print "language=",     plan_setting($d, "language",     "zzz"), "\n";
    print "template=",     plan_setting($d, "template",     "zzz"), "\n";
' 2>&1)
[[ "$full_out" == *"install_type=standalone"* ]] && ok "template-FULL beats module config for install_type" || fail "install_type resolution wrong: $full_out"
[[ "$full_out" == *"db_driver=mysql"*         ]] && ok "template-FULL beats module config for db_driver"    || fail "db_driver resolution wrong: $full_out"
[[ "$full_out" == *"language=bg"*             ]] && ok "template-FULL beats module config for language"     || fail "language resolution wrong: $full_out"
[[ "$full_out" == *"template=business"*       ]] && ok "template-FULL beats module config for template"     || fail "template resolution wrong: $full_out"

step "plan_setting: template=EMPTY → module config wins"
empty_out=$(perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e '
    use strict; use warnings;
    use virtual_server;
    our $module_config_directory = "/tmp/mw-tmpl-cfg";
    our $module_name             = "virtualmin-microweber";
    our %config = (
        default_install_type => "symlink",
        default_db_driver    => "sqlite",
        default_language     => "en",
        default_template     => "default",
    );
    our %text = ();
    do "'"$REPO_ROOT"'/plugin/virtualmin-microweber-lib.pl" or die "load lib: $@";
    my $d = { dom => "x.example.com", user => "x", home => "/home/x",
              template => "EMPTY" };
    print "install_type=", plan_setting($d, "install_type", "zzz"), "\n";
    print "db_driver=",    plan_setting($d, "db_driver",    "zzz"), "\n";
    print "language=",     plan_setting($d, "language",     "zzz"), "\n";
    print "template=",     plan_setting($d, "template",     "zzz"), "\n";
' 2>&1)
[[ "$empty_out" == *"install_type=symlink"* ]] && ok "module config install_type=symlink" || fail "install_type resolution wrong: $empty_out"
[[ "$empty_out" == *"db_driver=sqlite"*     ]] && ok "module config db_driver=sqlite"     || fail "db_driver resolution wrong: $empty_out"
[[ "$empty_out" == *"language=en"*          ]] && ok "module config language=en"          || fail "language resolution wrong: $empty_out"
[[ "$empty_out" == *"template=default"*     ]] && ok "module config template=default"     || fail "template resolution wrong: $empty_out"

step "plan_setting: no template, empty config → caller fallback wins"
fb_out=$(perl -I "$STUB_DIR" -I "$REPO_ROOT/plugin" -e '
    use strict; use warnings;
    use virtual_server;
    our $module_config_directory = "/tmp/mw-tmpl-cfg";
    our $module_name             = "virtualmin-microweber";
    our %config = ();   # no defaults at all
    our %text = ();
    do "'"$REPO_ROOT"'/plugin/virtualmin-microweber-lib.pl" or die "load lib: $@";
    my $d = {};
    print "install_type=", plan_setting($d, "install_type", "FALLBACK"), "\n";
    print "unknown_key=",  plan_setting($d, "unknown_key",  "FALLBACK"), "\n";
' 2>&1)
[[ "$fb_out" == *"install_type=FALLBACK"* ]] && ok "no-template → fallback" || fail "fallback branch wrong: $fb_out"
[[ "$fb_out" == *"unknown_key=FALLBACK"*  ]] && ok "unknown key → fallback (safe allowlist)" || fail "allowlist branch wrong: $fb_out"

# ---------------------------------------------------------------
# Summary
# ---------------------------------------------------------------
echo
if [[ $fails -eq 0 ]]; then
    printf '%sPer-plan template defaults simulated successfully.%s\n' "$C_GREEN" "$C_RESET"
    exit 0
else
    printf '%s%d check(s) failed.%s\n' "$C_RED" "$fails" "$C_RESET"
    exit 1
fi

#!/usr/bin/perl
# virtual_feature.pl
# Virtualmin plugin hooks for the virtualmin-microweber module.
#
# Each `feature_*` function is a Virtualmin extension point. The virtual
# server core calls these when a domain is created, deleted, backed up,
# etc., so this file is the actual integration point between Virtualmin
# and Microweber.
#
# The shared library (virtualmin-microweber-lib.pl) already handles
# configuration, path helpers, and webhook notification. This file
# focuses on wiring hooks to shell scripts under scripts/ and emitting
# the progress lines Virtualmin expects.

use strict;
use warnings;

# Load the shared lib robustly. Virtualmin's `foreign_call`
# (which dispatches feature_links and friends from another
# process) does NOT `chdir` into the plugin directory first, so
# `do './virtualmin-microweber-lib.pl'` alone would silently miss
# when CWD is `/usr/share/webmin/virtual-server/` etc.
# Resolve relative to this script's own directory via __FILE__.
our $__self_dir;
BEGIN {
    require File::Basename;
    $__self_dir = File::Basename::dirname(__FILE__);
}
# Only `do` the lib if our config-derived vars aren't already
# populated — otherwise the simulators (which pre-load the lib via
# their own `do`) trigger "Subroutine redefined" noise on every
# helper, and the warnings pollute stdout-based assertions.
do "$__self_dir/virtualmin-microweber-lib.pl"
    if -r "$__self_dir/virtualmin-microweber-lib.pl"
    && !defined(&get_mw_install_path);

our (%text, %config, $module_name, $module_root_directory);
our ($mw_shared_path, $mw_dashboard_url,
     $mw_default_install_type, $mw_default_db_driver,
     $mw_default_language, $mw_default_template, $mw_php_mode);

# ============================================================
# REQUIRED: Feature identification
# ============================================================

sub feature_name {
    return $text{'feature_name'} || "Microweber CMS";
}

sub feature_label {
    my ($edit_form) = @_;
    return $text{'feature_label'} || "Install Microweber CMS";
}

# Always show the checkbox on the create/edit-domain form.
sub feature_losable       { return 0; }
sub feature_always_local  { return 1; }

# ============================================================
# Dependency checks
# ============================================================

sub feature_check {
    if (!&has_command('php')) {
        return $text{'feature_check_php'} ||
               "PHP is not installed on the system";
    }
    if (!has_shared_microweber()) {
        my $msg = $text{'feature_check_shared'} ||
                  "Microweber shared installation not found at \$1. " .
                  "Run download from the Laravel dashboard first.";
        $msg =~ s/\$1/$mw_shared_path/g;
        return $msg;
    }
    return undef;
}

sub feature_depends {
    my ($d) = @_;
    # Virtualmin treats the return value as an ERROR STRING when the
    # dependency is unmet (anything truthy = fail). Return undef on
    # happy path. Microweber requires the `web` feature because its
    # installer symlinks public_html → microweber/public; without a
    # webserver there is nowhere for that symlink to be served from.
    return $d->{'web'} ? undef
                      : ($text{'feature_depends_web'}
                         || "Microweber needs the Apache website feature enabled first.");
}

sub feature_clash {
    my ($d) = @_;
    return undef;
}

# feature_suitable($parentdom, $aliasdom, $subdom)
# Virtualmin gate: "can this feature be offered on this server type?"
# Default Virtualmin assumption is "no" unless the plugin says
# otherwise. Microweber works fine on top-level domains and sub-servers
# (both get their own public_html); alias domains just forward to
# another site and have no filesystem root of their own, so MW can't
# install there.
sub feature_suitable {
    my ($parentdom, $aliasdom, $subdom) = @_;
    return $aliasdom ? 0 : 1;
}

# ============================================================
# Feature setup (domain creation / feature enable)
# ============================================================

sub feature_setup {
    my ($d) = @_;

    my $msg = $text{'feature_setup_start'} ||
              "Installing Microweber CMS for \$1 ..";
    $msg =~ s/\$1/$d->{'dom'}/g;
    &$virtual_server::first_print($msg);

    my $install_path = get_mw_install_path($d);
    my $public_html  = get_domain_public_html($d);
    my $user         = $d->{'user'};
    my $group        = $d->{'group'} || $d->{'ugroup'} || $user;
    my $php          = get_php_binary($d);

    # Ensure the install directory exists before handing off to the shell
    # script. Use Webmin's make_dir for consistent mode + ownership.
    if (!-d $install_path) {
        &make_dir($install_path, 0755);
    }

    my $script = plugin_script('install-microweber.sh');
    if (!-x $script) {
        &$virtual_server::second_print(
            ($text{'feature_setup_failed'} || ".. installation failed: \$1")
            =~ s/\$1/install script missing: $script/r
        );
        return 0;
    }

    # Resolve defaults: template first (per-plan), then module config,
    # then hardcoded fallback. This lets operators have "Basic plan
    # defaults to symlink+sqlite+en" while "Pro plan defaults to
    # standalone+mysql+en+business-template" without any flag on the
    # create-domain form.
    my $install_type = plan_setting($d, 'install_type', $mw_default_install_type);
    my $db_driver    = plan_setting($d, 'db_driver',    $mw_default_db_driver);
    my $language     = plan_setting($d, 'language',     $mw_default_language);
    my $template     = plan_setting($d, 'template',     $mw_default_template);

    my $cmd = join(' ',
        quotemeta($script),
        quotemeta($install_path),
        quotemeta($mw_shared_path),
        quotemeta($public_html),
        quotemeta($user),
        quotemeta($group),
        quotemeta($php),
        quotemeta($d->{'dom'}),
        quotemeta($install_type),
        quotemeta($db_driver),
        quotemeta($language),
        quotemeta($template),
        quotemeta(plan_setting($d, 'default_content', '1')),
    );

    my $output = &backquote_logged("$cmd 2>&1");
    my $exit   = $?;

    if ($exit != 0) {
        my $fail = $text{'feature_setup_failed'} ||
                   ".. installation failed: \$1";
        $fail =~ s/\$1/$output/g;
        &$virtual_server::second_print($fail);
        return 0;
    }

    # Switch the domain's PHP execution mode to a CGI-family mode
    # (fcgid, else plain suEXEC cgi) instead of FPM. MW writes user
    # content as the domain owner; a CGI mode keeps the request-time
    # uid aligned with file ownership, which avoids the
    # FPM-pool-runs-as-www-data class of permission surprises around
    # userfiles/media uploads + cache. Idempotent: no-op when the
    # domain is already in a non-FPM CGI mode. Soft-fail — the install
    # already succeeded; FPM still works, just with known sharp edges.
    eval {
        ensure_php_mode($d);
    };
    if ($@) {
        &$virtual_server::second_print(
            ".. PHP mode switch to CGI failed (non-fatal): $@");
    }

    # Confine the domain's PHP to its own home + the shared Microweber
    # tree + /tmp via open_basedir. suEXEC already runs each site as its
    # own uid, and home dirs are 0750, so cross-account reads are already
    # blocked; this is defense-in-depth that also stops a tenant's PHP
    # from reading world-readable paths outside its home. Idempotent, and
    # soft-fail — the install already succeeded. Shares the exact value
    # logic with ensure_php_open_basedir so install + repair stay in sync.
    eval {
        ensure_php_open_basedir($d);
    };
    if ($@) {
        &$virtual_server::second_print(
            ".. open_basedir hardening failed (non-fatal): $@");
    }

    # Mirror state into the Laravel dashboard; soft-fail.
    eval {
        notify_laravel_dashboard("installed", $d, {
            install_path => $install_path,
            install_type => $install_type,
            db_driver    => $db_driver,
            language     => $language,
            template     => $template,
            php_binary   => $php,
        });
    };

    &$virtual_server::second_print($text{'feature_setup_done'} || ".. done");
    return 1;
}

# Switch the domain to a CGI-family PHP execution mode if it isn't
# already on one. Called after install-microweber.sh succeeds. Wraps
# the Virtualmin CLI rather than the perl API so failures are localised
# to a shell call we can log + ignore (the install authority is the
# plugin, not the PHP-mode toggle).
#
# $mw_php_mode is a space-separated, ordered preference list (default
# "fcgid cgi"): we try each `modify-web --mode <m>` in turn and stop at
# the first that succeeds, so a host without fcgid still lands on plain
# suEXEC cgi rather than being left on FPM. Already in any non-FPM mode
# from the list → no-op.
sub ensure_php_mode {
    my ($d) = @_;
    my $dom  = $d->{'dom'};
    return unless $dom;
    my $vmin = '/usr/sbin/virtualmin';
    return unless -x $vmin;

    my @modes = grep { length } split(/\s+/, ($mw_php_mode || 'fcgid cgi'));
    @modes = ('fcgid', 'cgi') unless @modes;

    # Read current PHP execution mode via list-domains --json. JSON
    # output is more robust than the multiline regex we used to do —
    # the field name php_execution_mode is stable across Virtualmin
    # versions, whereas the multiline label has shifted before
    # ("PHP script execution mode" vs "PHP execution mode").
    my $current = `$vmin list-domains --domain @{[quotemeta($dom)]} --json 2>/dev/null`;
    if (defined($current) && length($current)) {
        eval { require JSON::PP; };
        if (!$@) {
            my $parsed;
            eval { $parsed = JSON::PP::decode_json($current); };
            if (!$@ && ref($parsed) eq 'HASH'
                    && ref($parsed->{'data'}) eq 'ARRAY'
                    && ref($parsed->{'data'}[0]) eq 'HASH'
                    && ref($parsed->{'data'}[0]{'values'}) eq 'HASH') {
                my $mode = $parsed->{'data'}[0]{'values'}{'php_execution_mode'};
                # JSON list-domains wraps single-string values in a 1-elt array.
                $mode = $mode->[0] if ref($mode) eq 'ARRAY';
                # Already on one of our preferred (non-FPM) modes → done.
                if (defined($mode) && grep { $_ eq $mode } @modes) {
                    return;
                }
            }
        }
    }

    # modify-web does NOT support --json (Virtualmin write commands
    # are positional-arg only). Try each preferred mode until one is
    # accepted; status from exit code.
    my $last_err = '';
    for my $mode (@modes) {
        my $cmd = sprintf('%s modify-web --domain %s --mode %s 2>&1',
                          $vmin, quotemeta($dom), quotemeta($mode));
        my $out = `$cmd`;
        if ($? == 0) {
            return;
        }
        $last_err = "mode=$mode: $out";
    }
    die "modify-web failed for all modes (@modes): $last_err";
}

# Set the domain's PHP open_basedir to "<home>/:<shared tree>/:/tmp/".
# The home must be the specific domain home (not /home) or the
# restriction would let a tenant reach sibling homes; the shared tree
# ($mw_shared_path, /usr/share/microweber/latest) is required because
# every install symlinks its framework code (vendor, routes, bootstrap,
# Templates, ...) into it, so a home-only value would break the site.
# Idempotent: modify-php-ini just rewrites the value. Applied to every
# PHP version of the domain. Uses the Virtualmin CLI (same rationale as
# ensure_php_mode: localised, shell-level failure we can log + ignore).
sub ensure_php_open_basedir {
    my ($d) = @_;
    my $dom  = $d->{'dom'};
    my $home = $d->{'home'};
    return unless $dom && $home;
    my $vmin = '/usr/sbin/virtualmin';
    return unless -x $vmin;

    my $shared = $mw_shared_path || '/usr/share/microweber/latest';
    my $value  = "$home/:$shared/:/tmp/";

    my $cmd = sprintf(
        '%s modify-php-ini --domain %s --ini-name open_basedir --ini-value %s 2>&1',
        $vmin, quotemeta($dom), quotemeta($value));
    my $out = `$cmd`;
    die "modify-php-ini open_basedir failed: $out" if $? != 0;
    return 1;
}

# ============================================================
# Feature removal (domain deletion / feature disable)
# ============================================================

sub feature_delete {
    my ($d) = @_;

    my $msg = $text{'feature_delete_start'} ||
              "Removing Microweber CMS from \$1 ..";
    $msg =~ s/\$1/$d->{'dom'}/g;
    &$virtual_server::first_print($msg);

    my $install_path = get_mw_install_path($d);
    my $public_html  = get_domain_public_html($d);

    my $script = plugin_script('uninstall-microweber.sh');
    if (-x $script) {
        my $cmd = join(' ',
            quotemeta($script),
            quotemeta($install_path),
            quotemeta($public_html),
        );
        my $output = &backquote_logged("$cmd 2>&1");
        if ($?) {
            my $fail = $text{'feature_delete_failed'} ||
                       ".. removal failed: \$1";
            $fail =~ s/\$1/$output/g;
            &$virtual_server::second_print($fail);
            # Continue to notify the dashboard so its state doesn't drift.
        }
    }

    eval {
        notify_laravel_dashboard("deleted", $d, {
            install_path => $install_path,
        });
    };

    &$virtual_server::second_print($text{'feature_delete_done'} || ".. done");
    return 1;
}

# ============================================================
# Disable / enable (domain suspend)
# ============================================================

sub feature_disable {
    my ($d) = @_;

    my $msg = $text{'feature_disable_start'} ||
              "Disabling Microweber for \$1 ..";
    $msg =~ s/\$1/$d->{'dom'}/g;
    &$virtual_server::first_print($msg);

    # Apache/Nginx suspension is already handled by the web feature, so we
    # just notify the dashboard to mark the install inactive.
    eval { notify_laravel_dashboard("disabled", $d); };

    &$virtual_server::second_print(
        $text{'feature_disable_done'} || ".. done");
    return 1;
}

sub feature_enable {
    my ($d) = @_;

    my $msg = $text{'feature_enable_start'} ||
              "Re-enabling Microweber for \$1 ..";
    $msg =~ s/\$1/$d->{'dom'}/g;
    &$virtual_server::first_print($msg);

    eval { notify_laravel_dashboard("enabled", $d); };

    &$virtual_server::second_print(
        $text{'feature_enable_done'} || ".. done");
    return 1;
}

# ============================================================
# Global / per-system sidebar quick access
# ============================================================
#
# Virtualmin's get_all_global_links() harvests `settings_links`
# from every registered plugin and renders them on the Virtualmin
# System Settings page / left sidebar. Returning a single entry
# here is what makes "Microweber CMS Manager" show up as a
# top-level system-scoped link (not per-domain) so an operator
# can jump to the plugin index / dashboard in one click from
# anywhere in Virtualmin.

sub settings_links {
    # Only server-relative URLs work here: Virtualmin's
    # get_all_global_links() prefixes anything that doesn't start
    # with "/" with "/virtual-server/", which would mangle a
    # fully-qualified dashboard URL into
    # /virtual-server/https://.../admin. That's why we ship a
    # single link to our Webmin module's own index.cgi — its page
    # already has an "Open Dashboard" button that jumps to the
    # external dashboard URL the operator configured.
    return (
        {
            'link'  => "/$module_name/",
            'title' => $text{'settings_link_title'}
                     || 'Microweber CMS Manager',
            'icon'  => 'web',
            'cat'   => 'setting',
        },
    );
}

# ============================================================
# Menu links in the virtual server page
# ============================================================

sub feature_links {
    my ($d) = @_;

    # Virtualmin only calls feature_links for domains where this
    # feature is enabled, so we always return at least one entry —
    # previously an is_mw_installed early-return left the sidebar
    # empty between "feature enabled" and "install finished", which
    # surfaced to operators as "Microweber isn't in the sidebar".
    my $dash_url  = $mw_dashboard_url;
    my $admin_url = "https://" . $d->{'dom'} . "/admin";
    my $mod_url   = "/$module_name/";

    # Domain names are [a-z0-9.-], already URL-safe — skip urlize()
    # so this sub works in the plugin package where WebminCore's
    # exports aren't visible (plugin_call runs us under
    # `virtualmin_microweber::` which doesn't inherit main::urlize).
    my @links = (
        {
            'mod'    => $module_name,
            'desc'   => $text{'link_manage'} || "Microweber CMS Manager",
            'url'    => "$dash_url/domain/" . $d->{'dom'},
            'cat'    => 'services',
            'target' => '_blank',
        },
    );

    # Inline the "is MW installed?" check: feature_links runs via
    # Virtualmin's foreign_call under the plugin's own namespace,
    # where `is_mw_installed` (defined in our -lib.pl) may not be
    # visible depending on how Webmin loaded the lib this request.
    # A direct `-f` test has no cross-package dependency.
    my $install_marker = ($d->{'home'} || '') . '/microweber/config/microweber.php';
    if (-f $install_marker) {
        # Installed — offer the admin shortcut too.
        push @links, {
            'mod'    => $module_name,
            'desc'   => $text{'link_admin'} || "Open Microweber Admin",
            'url'    => $admin_url,
            'cat'    => 'services',
            'target' => '_blank',
        };
    } else {
        # Feature toggled on but MW isn't on disk yet (first-run
        # race, failed feature_setup, or manual removal). Give the
        # operator a link straight to the plugin's own page so they
        # can see the status and retry the install.
        push @links, {
            'mod'    => $module_name,
            'desc'   => $text{'link_status'} || "Microweber install status",
            'url'    => $mod_url,
            'cat'    => 'services',
        };
    }

    return @links;
}

# ============================================================
# Webmin access for domain owners
# ============================================================

sub feature_webmin {
    my ($d, $all) = @_;
    # Grant the domain owner access to this module, scoped to their domain.
    return ( [ $module_name, { 'dom' => $d->{'dom'} } ] );
}

# ============================================================
# Backup and restore
# ============================================================

sub feature_backup {
    my ($d, $file) = @_;

    &$virtual_server::first_print(
        $text{'feature_backup_start'} || "Backing up Microweber installation ..");

    my $install_path = get_mw_install_path($d);
    if (!-d $install_path) {
        # Nothing to back up — return success so Virtualmin doesn't abort.
        &$virtual_server::second_print(
            $text{'feature_backup_done'} || ".. done");
        return 1;
    }

    my $cmd = "tar czf " . quotemeta($file) .
              " -C " . quotemeta($d->{'home'}) . " microweber";
    my $output = &backquote_logged("$cmd 2>&1");
    if ($?) {
        &$virtual_server::second_print(
            $text{'feature_backup_failed'} || ".. backup failed");
        return 0;
    }

    &$virtual_server::second_print(
        $text{'feature_backup_done'} || ".. done");
    return 1;
}

sub feature_restore {
    my ($d, $file) = @_;

    &$virtual_server::first_print(
        $text{'feature_restore_start'} || "Restoring Microweber installation ..");

    if (!-r $file) {
        &$virtual_server::second_print(
            $text{'feature_restore_failed'} || ".. restore failed");
        return 0;
    }

    my $cmd = "tar xzf " . quotemeta($file) .
              " -C " . quotemeta($d->{'home'});
    my $output = &backquote_logged("$cmd 2>&1");
    if ($?) {
        &$virtual_server::second_print(
            $text{'feature_restore_failed'} || ".. restore failed");
        return 0;
    }

    # Restore ownership to the domain user.
    my $install_path = get_mw_install_path($d);
    if (-d $install_path) {
        my $user  = $d->{'user'};
        my $group = $d->{'group'} || $d->{'ugroup'} || $user;
        system("chown -R " . quotemeta("$user:$group") . " " .
               quotemeta($install_path));
    }

    &$virtual_server::second_print(
        $text{'feature_restore_done'} || ".. done");
    return 1;
}

# ============================================================
# Per-plan / per-template defaults
# ============================================================
#
# Virtualmin plans share an underlying "server template". We piggyback
# on that — the operator edits Virtualmin → Server Templates → <plan>
# and finds a "Microweber CMS" section (template_section) with four
# fields whose input + save paths are template_input / template_parse.
# `feature_setup` reads them via `plan_setting($d, …)`, which falls
# back to the module config and then to hardcoded defaults so plans
# that opt out get sensible behaviour too.

# HTML-form-safe prefix for input names. $module_name is
# "virtualmin-microweber" — non-alphanumerics get mapped to
# underscores so the emitted input names are legal per HTML4.
our $tmpl_input_prefix = $module_name;
$tmpl_input_prefix =~ s/[^A-Za-z0-9]/_/g;

sub template_section {
    return ( "web", $text{'tmpl_section'} || "Microweber CMS" );
}

sub template_input {
    my ($tmpl) = @_;
    my $mn = $module_name;

    my $it = defined($tmpl->{"${mn}_install_type"}) ? $tmpl->{"${mn}_install_type"} : '';
    my $db = defined($tmpl->{"${mn}_db_driver"})    ? $tmpl->{"${mn}_db_driver"}    : '';
    my $lg = defined($tmpl->{"${mn}_language"})     ? $tmpl->{"${mn}_language"}     : '';
    my $tp = defined($tmpl->{"${mn}_template"})     ? $tmpl->{"${mn}_template"}     : '';

    # Default-plan radio has one more entry ("Default from module config"
    # = empty string); non-default plans drop it so their explicit pick
    # always wins.
    my $is_default = $tmpl->{'default'} ? 1 : 0;
    my $blank_label = $text{'tmpl_inherit'} || "Inherit from module config";

    my $install_radio = &ui_radio("${tmpl_input_prefix}_install_type", $it,
        [ ($is_default ? ( ) : ( [ '', $blank_label ] )),
          [ 'symlink',    $text{'tmpl_install_symlink'}    || "Symlink (share vendor with other installs)" ],
          [ 'standalone', $text{'tmpl_install_standalone'} || "Standalone (full copy, self-contained)" ] ]);

    my $db_radio = &ui_radio("${tmpl_input_prefix}_db_driver", $db,
        [ ($is_default ? ( ) : ( [ '', $blank_label ] )),
          [ 'sqlite', $text{'tmpl_db_sqlite'} || "SQLite (per-domain file, no MySQL needed)" ],
          [ 'mysql',  $text{'tmpl_db_mysql'}  || "MySQL (use Virtualmin-provisioned DB)" ] ]);

    # Language + template free-text: Microweber supports many locales
    # and arbitrary template slugs, so we don't lock them into a radio.
    my $lang_input = &ui_textbox("${tmpl_input_prefix}_language", $lg, 5) .
        " <i>" . ($text{'tmpl_language_hint'} || "(ISO 639-1 code, e.g. en, bg, de — blank = inherit)") . "</i>";

    my $tpl_input = &ui_textbox("${tmpl_input_prefix}_template", $tp, 30) .
        " <i>" . ($text{'tmpl_template_hint'} || "(template slug, e.g. default, business — blank = inherit)") . "</i>";

    return &ui_table_row($text{'tmpl_install_type_label'} || "Default install type", $install_radio) .
           &ui_table_row($text{'tmpl_db_driver_label'}    || "Default DB driver",     $db_radio) .
           &ui_table_row($text{'tmpl_language_label'}     || "Default language",      $lang_input) .
           &ui_table_row($text{'tmpl_template_label'}    || "Default template",      $tpl_input);
}

sub template_parse {
    my ($tmpl, $in) = @_;
    my $mn = $module_name;

    for my $key (qw(install_type db_driver language template)) {
        my $raw = $in->{"${tmpl_input_prefix}_${key}"};
        $tmpl->{"${mn}_${key}"} = defined($raw) ? $raw : '';
    }
}

# Module must evaluate to a true value.
1;

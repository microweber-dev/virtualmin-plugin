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
do "$__self_dir/virtualmin-microweber-lib.pl"
    if -r "$__self_dir/virtualmin-microweber-lib.pl";

our (%text, %config, $module_name, $module_root_directory);
our ($mw_shared_path, $mw_dashboard_url,
     $mw_default_install_type, $mw_default_db_driver);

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

    my $cmd = join(' ',
        quotemeta($script),
        quotemeta($install_path),
        quotemeta($mw_shared_path),
        quotemeta($public_html),
        quotemeta($user),
        quotemeta($group),
        quotemeta($php),
        quotemeta($d->{'dom'}),
        quotemeta($mw_default_install_type),
        quotemeta($mw_default_db_driver),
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

    # Mirror state into the Laravel dashboard; soft-fail.
    eval {
        notify_laravel_dashboard("installed", $d, {
            install_path => $install_path,
            install_type => $mw_default_install_type,
            db_driver    => $mw_default_db_driver,
            php_binary   => $php,
        });
    };

    &$virtual_server::second_print($text{'feature_setup_done'} || ".. done");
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

# Module must evaluate to a true value.
1;

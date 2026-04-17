# virtualmin-microweber-lib.pl
# Shared helper library for the virtualmin-microweber Webmin module.
#
# Provides small, pure helpers used by virtual_feature.pl, index.cgi and any
# CGI/admin scripts the module ships. Does not implement feature logic —
# that lives in virtual_feature.pl.

use strict;
use warnings;
use WebminCore;

our (%config, %text, %in, $module_name, $module_root_directory);

&init_config();
&foreign_require("virtual-server");

# --------------------------------------------------------------
# Configurable paths (overridable via module config)
# --------------------------------------------------------------

our $mw_shared_path  = $config{'shared_path'}   || "/usr/share/microweber/latest";
our $mw_dashboard_url = $config{'dashboard_url'} || "https://localhost:8443";
our $mw_default_install_type = $config{'default_install_type'} || "symlink";
our $mw_default_db_driver    = $config{'default_db_driver'}    || "sqlite";
our $mw_webhook_key = $config{'webhook_key'} || "";

# Webhook endpoint path (relative to dashboard URL).
our $mw_webhook_path = "/api/virtualmin/webhook";

# HTTP timeout (seconds) when notifying the Laravel dashboard.
our $mw_webhook_timeout = 5;

# --------------------------------------------------------------
# Domain helpers
# --------------------------------------------------------------

sub get_domain_home {
    my ($d) = @_;
    return $d->{'home'};
}

sub get_domain_public_html {
    my ($d) = @_;
    return $d->{'home'} . "/public_html";
}

sub get_mw_install_path {
    my ($d) = @_;
    return $d->{'home'} . "/microweber";
}

sub is_mw_installed {
    my ($d) = @_;
    my $path = get_mw_install_path($d);
    return -f "$path/config/microweber.php" ? 1 : 0;
}

# --------------------------------------------------------------
# Environment helpers
# --------------------------------------------------------------

sub get_php_binary {
    my ($d) = @_;
    # Prefer Virtualmin's domain-specific PHP. Fall back to `php` in PATH.
    my $php;
    eval {
        $php = &virtual_server::get_domain_php_command($d);
    };
    return $php || "php";
}

sub has_shared_microweber {
    return -d $mw_shared_path && -f "$mw_shared_path/artisan";
}

# --------------------------------------------------------------
# Webhook notification
# --------------------------------------------------------------

# Notify the Laravel dashboard of a domain event. Soft-fails on any
# HTTP/network error — the plugin's own operation is the source of truth,
# the dashboard just mirrors state.
sub notify_laravel_dashboard {
    my ($event, $d) = @_;

    return 0 unless $mw_dashboard_url;

    my $url = $mw_dashboard_url . $mw_webhook_path;

    my $data = "event=" . &urlize($event) .
               "&domain=" . &urlize($d->{'dom'}) .
               "&user="   . &urlize($d->{'user'}  || "") .
               "&home="   . &urlize($d->{'home'}  || "");

    my @headers;
    if ($mw_webhook_key) {
        push @headers, [ "X-Webhook-Key", $mw_webhook_key ];
    }
    push @headers, [ "Content-Type", "application/x-www-form-urlencoded" ];

    my ($page, $error);
    eval {
        ($page, $error) = &http_download(
            $url, undef, undef, undef,
            0, 0, undef, undef,
            \@headers,
            $mw_webhook_timeout,
            "POST", $data
        );
    };
    return $@ ? 0 : ($error ? 0 : 1);
}

# --------------------------------------------------------------
# Shell command helper
# --------------------------------------------------------------

# Build a shell command from the plugin scripts/ directory. Returns the
# absolute path to the script.
sub plugin_script {
    my ($name) = @_;
    return "$module_root_directory/scripts/$name";
}

1;

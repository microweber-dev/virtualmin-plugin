# virtualmin-microweber-lib.pl
# Shared helper library for the virtualmin-microweber Webmin module.
#
# Provides small, pure helpers used by virtual_feature.pl, index.cgi and any
# CGI/admin scripts the module ships. Does not implement feature logic —
# that lives in virtual_feature.pl.

use strict;
use warnings;
use WebminCore;
use Digest::SHA qw(hmac_sha256_hex);
use POSIX qw(strftime);

our (%config, %text, %in, $module_name, $module_root_directory,
     $module_config_directory);

&init_config();
&foreign_require("virtual-server");

# --------------------------------------------------------------
# Configurable paths (overridable via module config)
# --------------------------------------------------------------

our $mw_shared_path  = $config{'shared_path'}   || "/usr/share/microweber/latest";
our $mw_dashboard_url = $config{'dashboard_url'} || "https://localhost:8443";
our $mw_default_install_type = $config{'default_install_type'} || "symlink";
our $mw_default_db_driver    = $config{'default_db_driver'}    || "sqlite";
our $mw_default_language     = $config{'default_language'}     || "en";
our $mw_default_template     = $config{'default_template'}     || "default";

# Preferred PHP execution mode(s) for Microweber domains, tried in order
# until one is accepted by `modify-web` — so hosts that lack fcgid fall
# back to plain suEXEC cgi. Both run PHP as the domain owner (not the
# www-data FPM pool), which keeps userfiles/media + cache writes aligned
# with file ownership. Space-separated; set to a single value to pin one.
our $mw_php_mode = $config{'php_mode'} || "fcgid cgi";

our $mw_webhook_key = $config{'webhook_key'} || "";

# Webhook endpoint path (relative to dashboard URL).
our $mw_webhook_path = $config{'webhook_path'} || "/api/virtualmin/webhook";

# HTTP timeout (seconds) when notifying the Laravel dashboard.
our $mw_webhook_timeout = $config{'webhook_timeout'} || 5;

# Number of retry attempts on transient (network) failure.
our $mw_webhook_retries = defined $config{'webhook_retries'}
    ? $config{'webhook_retries'} : 1;

# Log file for webhook attempts. Stored under the module's config
# directory, which Webmin creates automatically per module.
our $mw_webhook_log = ($module_config_directory || "/tmp") . "/webhook.log";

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
# Plan / template settings resolution
# --------------------------------------------------------------
#
# Operators edit Virtualmin → Server Templates → <plan> → "Microweber
# CMS" to set per-plan defaults for install_type / db_driver / language
# / template. This helper looks those up with a three-level fallback:
#
#   1. The current domain's server template (what the operator picked)
#   2. The module-wide config (Webmin → Microweber CMS Manager → Config)
#   3. The hardcoded fallback passed in as $fallback.
#
# Valid $key values: "install_type", "db_driver", "language",
# "template". Anything else returns $fallback directly — we don't
# want arbitrary config-key lookups to be a surprise attack surface.

sub plan_setting {
    my ($d, $key, $fallback) = @_;

    return $fallback unless defined($key) && length($key);
    return $fallback unless $key =~ /^(install_type|db_driver|language|template|default_content)$/;

    # 0. Per-call override via a scratch file. The dashboard API
    # writes `/tmp/mw-virtualmin-overrides/<domain>.txt` before
    # dispatching `virtualmin create-domain`, with `key=value` pairs,
    # so external callers can pick an MW template/language/db/install
    # type per request without pre-creating a plan for every option.
    # (Virtualmin's own `--field-<name>` mechanism requires fields to
    # be pre-registered as custom fields; per-plugin overrides aren't
    # supported there.) File is read once and cached per-request.
    if (ref($d) eq 'HASH' && $d->{'dom'}) {
        my $override = _api_override($d->{'dom'}, $key);
        return $override if defined($override) && $override ne '';
    }

    # 1. Template-level: load the template associated with this domain.
    if (ref($d) eq 'HASH' && $d->{'template'}) {
        my $tmpl;
        eval { $tmpl = &virtual_server::get_template($d->{'template'}); };
        if (!$@ && ref($tmpl) eq 'HASH') {
            my $v = $tmpl->{"${module_name}_${key}"};
            return $v if defined($v) && $v ne '';
        }
    }

    # 2. Module config.
    my $v = $config{"default_${key}"};
    return $v if defined($v) && $v ne '';

    # 3. Hardcoded caller default.
    return $fallback;
}

our $MW_API_OVERRIDE_DIR = '/tmp/mw-virtualmin-overrides';

# Read a single override value for $domain / $key from the scratch
# override file. Returns undef when the file or the key is absent.
# Per-process cache keyed by domain so plan_setting() calls for
# (domain, template), (domain, language), etc. only stat/read once.
{
    my %_cache;
    sub _api_override {
        my ($domain, $key) = @_;
        return undef unless $domain;

        if (!exists $_cache{$domain}) {
            my %h;
            my $path = "$MW_API_OVERRIDE_DIR/$domain.txt";
            if (-r $path) {
                if (open(my $fh, '<', $path)) {
                    while (my $line = <$fh>) {
                        chomp $line;
                        next if $line =~ /^\s*(#|$)/;
                        if ($line =~ /^([a-z_]+)=(.*)$/) {
                            $h{$1} = $2;
                        }
                    }
                    close($fh);
                }
            }
            $_cache{$domain} = \%h;
        }
        return $_cache{$domain}->{$key};
    }
}

# --------------------------------------------------------------
# Webhook notification
# --------------------------------------------------------------

# Encode a flat hash { string => string|number|bool|undef } as JSON.
# Intentionally minimal — we control every key and value we send, so we
# don't need a full JSON::PP dependency. Keys are emitted in sorted
# order so the HMAC signature is stable across Perl versions.
sub _encode_json_flat {
    my ($h) = @_;
    my @parts;
    for my $k (sort keys %$h) {
        my $v = $h->{$k};
        push @parts, _json_escape($k) . ":" . _json_value($v);
    }
    return "{" . join(",", @parts) . "}";
}

sub _json_escape {
    my ($s) = @_;
    $s = "" unless defined $s;
    $s =~ s/\\/\\\\/g;
    $s =~ s/"/\\"/g;
    $s =~ s/\x08/\\b/g;
    $s =~ s/\f/\\f/g;
    $s =~ s/\n/\\n/g;
    $s =~ s/\r/\\r/g;
    $s =~ s/\t/\\t/g;
    $s =~ s/([\x00-\x1f])/sprintf("\\u%04x", ord($1))/ge;
    return '"' . $s . '"';
}

sub _json_value {
    my ($v) = @_;
    return "null"                if !defined $v;
    return $v ? "true" : "false" if ref($v) eq 'JSON::PP::Boolean';
    # Treat plain numeric scalars as numbers; everything else as a string.
    if (!ref($v) && $v =~ /^-?\d+(?:\.\d+)?$/) {
        return $v;
    }
    return _json_escape($v);
}

# Append one line to the webhook log, ignoring any I/O errors — logging
# must never break the calling flow.
sub _webhook_log {
    my ($line) = @_;
    return unless $mw_webhook_log;
    eval {
        open(my $fh, ">>", $mw_webhook_log) or return;
        my $ts = strftime("%Y-%m-%dT%H:%M:%S", localtime);
        print $fh "[$ts] $line\n";
        close($fh);
    };
}

# Notify the Laravel dashboard of a domain event. Soft-fails on any
# HTTP/network error — the plugin's own operation is the source of truth,
# the dashboard just mirrors state.
#
# Args:
#   $event  — one of installed|deleted|disabled|enabled|modified
#   $d      — Virtualmin domain hash
#   $extras — optional hashref of additional fields to include in the
#             JSON payload (install_path, install_type, php_version, ...)
#
# Returns 1 on HTTP 2xx, 0 on any error.
sub notify_laravel_dashboard {
    my ($event, $d, $extras) = @_;
    $extras ||= {};

    return 0 unless $mw_dashboard_url;

    my $url = $mw_dashboard_url . $mw_webhook_path;

    # Build payload. Caller-supplied extras win over the defaults so a
    # hook can override php_version from Virtualmin if it already knows.
    my %payload = (
        event     => $event,
        domain    => $d->{'dom'}  || "",
        user      => $d->{'user'} || "",
        home      => $d->{'home'} || "",
        timestamp => time(),
        %$extras,
    );

    my $body = _encode_json_flat(\%payload);

    # Headers: JSON content-type, timestamp, and HMAC signature (if key set).
    #
    # Header keys must match Webmin's http_post auto-header casing
    # EXACTLY, otherwise Webmin's dedup filter
    # (`grep { !$headers->{$_->[0]} } @headers`) misses the match and
    # BOTH headers go on the wire. Webmin pushes
    #   [ "Content-type", "application/x-www-form-urlencoded" ]
    #   [ "User-agent",   "Webmin" ]
    # at web-lib-funcs.pl:3385 — lowercase-t "Content-type" and
    # lowercase-a "User-agent". If we sent "Content-Type" + "User-Agent"
    # (with capitals), Laravel then saw TWO Content-type headers on
    # the inbound request, picked the first (form-urlencoded), and
    # parsed our JSON body as form data — so `$request->input('event')`
    # came back empty and every webhook was rejected with
    # `missing_required_fields`.
    my @headers = (
        [ "Content-type",         "application/json" ],
        [ "X-Webhook-Timestamp",  $payload{'timestamp'} ],
        [ "User-agent",           "virtualmin-microweber/1.0" ],
    );
    if (length $mw_webhook_key) {
        my $sig = hmac_sha256_hex($payload{'timestamp'} . "." . $body,
                                  $mw_webhook_key);
        push @headers, [ "X-Webhook-Signature", "sha256=$sig" ];
        # Keep X-Webhook-Key for older receivers that haven't adopted HMAC.
        push @headers, [ "X-Webhook-Key", $mw_webhook_key ];
    }

    # Parse URL once; http_post wants host/port/page/ssl separately.
    my ($host, $port, $page, $ssl);
    eval {
        ($host, $port, $page, $ssl) = &parse_http_url($url);
    };
    if ($@ || !$host) {
        _webhook_log("[$event] invalid dashboard_url=$url error=$@");
        return 0;
    }

    my $attempt = 0;
    my $max_attempts = 1 + ($mw_webhook_retries || 0);
    my $last_error;

    while ($attempt < $max_attempts) {
        $attempt++;
        my $error;
        my $resp;
        eval {
            # Webmin's http_post signature (positional, 14 slots):
            #   host, port, page, content, dest, error, cbfunc,
            #   ssl, user, pass, timeout, osdn, nocache, headers
            #
            # `headers` is a HASH ref ({name => value}), NOT an
            # array-of-pairs — Webmin iterates it with `keys %$h`.
            # Passing an arrayref crashes deep in http_post with
            # "Not a HASH reference at web-lib-funcs.pl".
            my %headers_hash = map { $_->[0] => $_->[1] } @headers;
            $resp = &http_post($host, $port, $page, $body,
                               undef,          # dest
                               \$error,        # error
                               undef,          # cbfunc
                               $ssl,           # ssl
                               undef,          # user
                               undef,          # pass
                               $mw_webhook_timeout,  # timeout
                               undef,          # osdn
                               undef,          # nocache
                               \%headers_hash);
        };
        if ($@) {
            $last_error = "eval: $@";
        } elsif ($error) {
            $last_error = $error;
        } else {
            _webhook_log("[$event] ok domain=$payload{'domain'} attempt=$attempt");
            return 1;
        }

        # Sleep briefly before retrying (not worth a retry on the last iter).
        sleep(1) if $attempt < $max_attempts;
    }

    _webhook_log("[$event] fail domain=$payload{'domain'} attempts=$attempt error=" .
                 ($last_error // "unknown"));
    return 0;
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

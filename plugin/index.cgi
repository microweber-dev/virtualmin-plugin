#!/usr/bin/perl
# index.cgi
# Main page for the virtualmin-microweber Webmin module.
#
# Renders a small status screen and a call-to-action to the Laravel-based
# Microweber Manager dashboard. Heavy lifting (installs, domain admin, etc.)
# lives in the dashboard; this page is mostly a jump-off point plus a
# sanity check that the plugin is wired up.

use strict;
use warnings;

require './virtualmin-microweber-lib.pl';

our (%text, %config, $module_name, $module_info);
our ($mw_shared_path, $mw_dashboard_url);

&ui_print_header(undef, $text{'index_title'} || "Microweber CMS Manager",
                 "", undef, 1, 1);

print "<p>", ($text{'index_desc'} ||
              "Auto-installs and manages Microweber CMS on Virtualmin virtual servers."),
      "</p>\n";

# --------------------------------------------------------------
# Status box — is the shared Microweber install present?
# --------------------------------------------------------------

my $have_shared = has_shared_microweber();
my $status_msg;
if ($have_shared) {
    $status_msg = $text{'index_status_ok'} ||
                  "Shared Microweber installation detected at \$1";
} else {
    $status_msg = $text{'index_status_missing'} ||
                  "Shared Microweber installation not found at \$1. " .
                  "Download it from the Microweber Manager dashboard first.";
}
$status_msg =~ s/\$1/&html_escape($mw_shared_path)/ge;

print &ui_alert_box($status_msg, $have_shared ? 'success' : 'warn'), "\n";

# --------------------------------------------------------------
# Domain count — how many virtual servers have the feature enabled?
# --------------------------------------------------------------

my $enabled_count = 0;
if (&foreign_check('virtual-server')) {
    &foreign_require('virtual-server');
    eval {
        my @doms = &virtual_server::list_domains();
        for my $d (@doms) {
            $enabled_count++ if $d->{$module_name};
        }
    };
}

my $count_msg = $text{'index_domain_count'} ||
                "\$1 virtual server(s) have Microweber enabled.";
$count_msg =~ s/\$1/$enabled_count/g;
print "<p>", &html_escape($count_msg), "</p>\n";

# --------------------------------------------------------------
# Primary actions: open the Laravel dashboard + update the shared install
# --------------------------------------------------------------

print &ui_hr();

print "<div style='margin:1em 0;'>\n";
print "  <a class='btn btn-primary' target='_blank' href=",
      "\"", &html_escape($mw_dashboard_url), "\">",
      &html_escape($text{'index_btn_open'} || "Open Microweber Manager dashboard"),
      "</a>\n";
if ($have_shared) {
    print "  &nbsp; <a class='btn btn-success' href='update.cgi'>",
          &html_escape($text{'index_btn_update'} || "Update Microweber"),
          "</a>\n";
}
print "</div>\n";

print "<p><small>",
      &html_escape($text{'index_dashboard_note'} ||
          "The dashboard opens in a new tab on the configured URL. Change it in Module Config."),
      "</small></p>\n";

if ($have_shared) {
    print "<p><small>",
          &html_escape($text{'index_update_note'} ||
              "Update Microweber pulls the latest code into the shared install, rebuilds the public assets every site serves, and clears tenant caches."),
          "</small></p>\n";
}

# --------------------------------------------------------------
# Secondary links: module config + help
# --------------------------------------------------------------

print &ui_hr();

my @links;
push @links, "<a href='../config.cgi?$module_name'>" .
             &html_escape($text{'index_link_config'} || "Module Configuration") .
             "</a>";
push @links, "<a target='_blank' href='help/intro.html'>" .
             &html_escape($text{'index_link_docs'} || "Documentation") .
             "</a>";

print "<p>", join(" | ", @links), "</p>\n";

&ui_print_footer("/", $text{'index_return'} || "Return to Webmin");

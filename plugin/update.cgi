#!/usr/bin/perl
# update.cgi
# Update page for the virtualmin-microweber Webmin module.
#
# Lets an admin update the shared Microweber install (git pull from origin,
# rebuild public assets, and clear every tenant's cache) straight from the
# Virtualmin UI, instead of SSHing in and running build scripts by hand.
# The heavy lifting lives in scripts/update-microweber.sh; this page is a
# thin UX wrapper that renders status + action buttons and shows the log.

use strict;
use warnings;

require './virtualmin-microweber-lib.pl';

our (%text, %config, %in, $module_name, $module_root_directory);
our ($mw_shared_path);

&ReadParse(\%in) if (!%in);

my $run    = $in{'run'}    || '';
my $script = "$module_root_directory/scripts/update-microweber.sh";

&ui_print_header(undef, $text{'update_title'} || "Update Microweber", "", undef, 1, 1);

if (!$mw_shared_path || !-d $mw_shared_path) {
    print &ui_alert_box(
        ($text{'update_no_shared'} ||
         "Shared Microweber installation not found at \$1."
        ) =~ s/\$1/&html_escape($mw_shared_path || '(unset)')/re,
        'warn');
    &ui_print_footer("", $text{'index_return'} || "Return to Webmin",
                     "index.cgi", $text{'update_back'} || "Microweber CMS Manager");
    exit;
}

# --------------------------------------------------------------
# Run an action (status/pull/build/cache/full) and show its log.
# --------------------------------------------------------------

my %label = (
    status => $text{'update_run_status'} || "Checking for updates",
    pull   => $text{'update_run_pull'}   || "Pulling latest code",
    build  => $text{'update_run_build'}  || "Rebuilding assets",
    cache  => $text{'update_run_cache'}  || "Clearing tenant caches",
    full   => $text{'update_run_full'}   || "Full update (pull + rebuild + clear caches)",
);

# Default view (no action yet) = cheap status so the admin sees where things stand.
my $mode = ($run && $label{$run}) ? $run : 'status';

print "<p>",
      &html_escape($text{'update_desc'} ||
        "Update the shared Microweber install that all hosted sites run from. Changes you push to the repository are pulled here; rebuilding refreshes the public assets every site serves; clearing caches makes them live."),
      "</p>\n";

if (!-x $script) {
    print &ui_alert_box(
        ($text{'update_no_script'} || "Update helper is missing or not executable: \$1")
          =~ s/\$1/&html_escape($script)/re,
        'warn');
}
else {
    # Capture combined output. The script always ends with "[exit:N]".
    my $cmd = "MW_SHARED_PATH=".quotemeta($mw_shared_path)." ".
              quotemeta($script)." ".quotemeta($mode)." 2>&1";
    my $out = &backquote_command($cmd);
    my $rc = ($out =~ /\[exit:(\d+)\]\s*$/) ? $1 : -1;
    $out =~ s/\[exit:\d+\]\s*$//;

    my $running = $label{$mode} || $mode;
    if ($run) {
        my $ok = ($rc == 0);
        print &ui_alert_box(
            &html_escape($running).": ".
            ($ok ? ($text{'update_ok'} || "completed successfully.")
                 : (($text{'update_fail'} || "finished with problems (exit \$1).")
                     =~ s/\$1/$rc/re)),
            $ok ? 'success' : 'warn');
    }
    print "<h3>", &html_escape($text{'update_log'} || "Output"), "</h3>\n";
    print "<pre style='background:#111;color:#eee;padding:12px;border-radius:6px;",
          "max-height:460px;overflow:auto;white-space:pre-wrap;'>",
          &html_escape($out), "</pre>\n";
}

# --------------------------------------------------------------
# Action buttons.
# --------------------------------------------------------------

print &ui_hr();
print "<table cellpadding=4><tr>\n";
for my $m (qw(status pull build cache full)) {
    print "<td>";
    print &ui_form_start("update.cgi", "post");
    print &ui_hidden("run", $m);
    print &ui_submit($label{$m});
    print &ui_form_end();
    print "</td>\n";
}
print "</tr></table>\n";

print "<p><small>",
      &html_escape($text{'update_note'} ||
        "Pull fast-forwards from the repository and is skipped safely if the shared tree has local edits. Rebuild runs composer + npm build and can take several minutes. Clearing caches runs across every tenant."),
      "</small></p>\n";

print &ui_hr();
print "<p><a href='index.cgi'>",
      &html_escape($text{'update_back'} || "Microweber CMS Manager"),
      "</a> | <a href='../config.cgi?$module_name'>",
      &html_escape($text{'index_link_config'} || "Module Configuration"),
      "</a></p>\n";

&ui_print_footer("index.cgi", $text{'update_back'} || "Microweber CMS Manager");

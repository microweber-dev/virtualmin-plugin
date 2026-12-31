# postinstall.pl
# Register the Microweber CMS Manager module in the Webmin ACL on install and
# upgrade so root — and every admin who already manages Virtualmin's
# 'virtual-server' module — can open it immediately.
#
# Webmin otherwise denies a freshly-deployed module with
#   "User <x> is not allowed to use the Microweber CMS Manager module"
# whenever it is missing from that user's line in /etc/webmin/webmin.acl. That
# is the case whenever the module is dropped in by copying/symlinking files
# instead of going through install-module.pl (which is how this plugin is
# often deployed alongside the shared Microweber tree).
#
# Webmin calls module_install() on a fresh install and module_upgrade() on an
# upgrade; both funnel to the same idempotent grant so re-deploys are safe.

sub module_install { return &mw_grant_acl_access(); }

sub module_upgrade { return &mw_grant_acl_access(); }

sub mw_grant_acl_access
{
my $mod = 'virtualmin-microweber';
my $cfg = $config_directory || '/etc/webmin';
my $aclfile = "$cfg/webmin.acl";
return 0 if (!-r $aclfile || !-w $aclfile);

my $lref = &read_file_lines($aclfile);
my $changed = 0;
foreach my $line (@$lref) {
	next if ($line !~ /^(\S+):\s*(.*)$/);
	my ($user, $mods) = ($1, $2);
	my @m = split(/\s+/, $mods);
	my %has = map { ($_, 1) } @m;
	# Grant to root always, and to any user who can already use Virtualmin.
	if (($user eq 'root' || $has{'virtual-server'}) && !$has{$mod}) {
		$line = "$user: ".join(" ", grep { length } @m, $mod);
		$changed++;
		}
	}
if ($changed) {
	&flush_file_lines($aclfile);
	}
return $changed;
}

1;

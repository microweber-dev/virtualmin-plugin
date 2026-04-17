# 02 — Virtualmin Plugin: `virtualmin-microweber`

> **Purpose**: Native Perl plugin that hooks Microweber into Virtualmin's domain lifecycle.

---

## Plugin Location

```
/usr/libexec/webmin/virtualmin-microweber/     # RHEL/CentOS/Alma/Rocky
# or
/usr/share/webmin/virtualmin-microweber/       # Debian/Ubuntu
```

---

## File Structure

```
virtualmin-microweber/
├── module.info                    # Module metadata
├── virtual_feature.pl             # ★ Core: Virtualmin feature hooks
├── virtualmin-microweber-lib.pl   # Shared library functions
├── index.cgi                      # Main module page (link to Laravel dashboard)
├── install.cgi                    # Manual install trigger CGI
├── config                         # Module configuration defaults
├── config.info                    # Config field descriptions for Webmin UI
├── defaultacl                     # Default access control
├── help/
│   └── intro.html                 # Help page
├── lang/
│   └── en                         # English language strings
├── images/
│   └── icon.gif                   # Module icon
└── scripts/
    ├── install-microweber.sh      # Shell script: install MW on a domain
    ├── uninstall-microweber.sh    # Shell script: remove MW from a domain
    └── scan-installations.sh      # Shell script: scan for MW installations
```

---

## `module.info`

```ini
desc=Microweber CMS Manager
version=1.0.0
category=server
depends=virtual-server
hidden=0
```

---

## `virtualmin-microweber-lib.pl`

```perl
use WebminCore;
&init_config();
&foreign_require("virtual-server");

$module_name = "virtualmin-microweber";

# Path to shared Microweber installation
$mw_shared_path = "/usr/share/microweber/latest";

# Path to the Laravel dashboard
$mw_dashboard_url = $config{'dashboard_url'} || "https://localhost:8443";

# Helper: get domain home directory
sub get_domain_home {
    my ($d) = @_;
    return $d->{'home'};
}

# Helper: get domain public_html
sub get_domain_public {
    my ($d) = @_;
    return $d->{'home'} . "/public_html";
}

# Helper: get Microweber install path
sub get_mw_install_path {
    my ($d) = @_;
    return $d->{'home'} . "/microweber";
}

# Helper: check if Microweber is installed
sub is_mw_installed {
    my ($d) = @_;
    my $path = get_mw_install_path($d);
    return -f "$path/config/microweber.php";
}

# Helper: get PHP binary for domain
sub get_php_binary {
    my ($d) = @_;
    # Use Virtualmin's PHP version detection
    my $php = &virtual_server::get_domain_php_command($d);
    return $php || "php";
}

1;
```

---

## `virtual_feature.pl` — Core Plugin Logic

```perl
do 'virtualmin-microweber-lib.pl';

# ============================================================
# REQUIRED: Feature identification
# ============================================================

sub feature_name {
    return "Microweber CMS";
}

sub feature_label {
    my ($edit_form) = @_;
    return "Install Microweber CMS";
}

# ============================================================
# OPTIONAL: Dependency checks
# ============================================================

sub feature_check {
    # Check that PHP is available
    if (!&has_command('php')) {
        return "PHP is not installed on the system";
    }
    # Check shared MW path exists
    if (!-d $mw_shared_path) {
        return "Microweber shared installation not found at $mw_shared_path. " .
               "Run download from the Laravel dashboard first.";
    }
    return undef;  # All good
}

sub feature_depends {
    my ($d) = @_;
    # Requires web (Apache/Nginx) feature
    return ("web");
}

sub feature_clash {
    my ($d) = @_;
    return undef;  # No conflicts
}

# ============================================================
# CORE: Feature setup (on domain creation / feature enable)
# ============================================================

sub feature_setup {
    my ($d) = @_;
    
    &$virtual_server::first_print("Installing Microweber CMS for $d->{'dom'}...");
    
    my $home = $d->{'home'};
    my $install_path = get_mw_install_path($d);
    my $public_html = get_domain_public($d);
    my $user = $d->{'user'};
    my $group = $d->{'group'} || $d->{'ugroup'};
    my $php = get_php_binary($d);
    
    # 1. Create Microweber directory
    if (!-d $install_path) {
        &make_dir($install_path, 0755);
    }
    
    # 2. Run the install script
    my $script = "$module_root_directory/scripts/install-microweber.sh";
    my $cmd = "$script " .
              quotemeta($install_path) . " " .
              quotemeta($mw_shared_path) . " " .
              quotemeta($public_html) . " " .
              quotemeta($user) . " " .
              quotemeta($group) . " " .
              quotemeta($php) . " " .
              quotemeta($d->{'dom'});
    
    my $output = &backquote_logged("$cmd 2>&1");
    my $exit = $?;
    
    if ($exit != 0) {
        &$virtual_server::second_print("... installation failed: $output");
        return 0;
    }
    
    # 3. Notify Laravel dashboard (webhook or direct DB insert)
    eval {
        &notify_laravel_dashboard("installed", $d);
    };
    
    &$virtual_server::second_print("... done");
    return 1;
}

# ============================================================
# CORE: Feature removal (on domain deletion / feature disable)
# ============================================================

sub feature_delete {
    my ($d) = @_;
    
    &$virtual_server::first_print("Removing Microweber CMS from $d->{'dom'}...");
    
    my $install_path = get_mw_install_path($d);
    my $public_html = get_domain_public($d);
    my $user = $d->{'user'};
    
    # 1. Run uninstall script
    my $script = "$module_root_directory/scripts/uninstall-microweber.sh";
    my $cmd = "$script " .
              quotemeta($install_path) . " " .
              quotemeta($public_html);
    
    my $output = &backquote_logged("$cmd 2>&1");
    
    # 2. Notify Laravel dashboard
    eval {
        &notify_laravel_dashboard("deleted", $d);
    };
    
    &$virtual_server::second_print("... done");
    return 1;
}

# ============================================================
# OPTIONAL: Temporary disable/enable
# ============================================================

sub feature_disable {
    my ($d) = @_;
    &$virtual_server::first_print("Disabling Microweber for $d->{'dom'}...");
    # Could rename/unlink public_html symlink
    &$virtual_server::second_print("... done");
    return 1;
}

sub feature_enable {
    my ($d) = @_;
    &$virtual_server::first_print("Re-enabling Microweber for $d->{'dom'}...");
    # Restore public_html symlink
    &$virtual_server::second_print("... done");
    return 1;
}

# ============================================================
# OPTIONAL: Feature links in domain menu
# ============================================================

sub feature_links {
    my ($d) = @_;
    
    return () unless is_mw_installed($d);
    
    my $dashboard_url = $mw_dashboard_url;
    
    return (
        {
            'mod'    => $module_name,
            'desc'   => "Manage Microweber",
            'url'    => "$dashboard_url/domain/" . $d->{'dom'},
            'cat'    => 'services',
            'target' => '_blank'
        },
        {
            'mod'    => $module_name,
            'desc'   => "Open Microweber Admin",
            'url'    => "https://" . $d->{'dom'} . "/admin",
            'cat'    => 'services',
            'target' => '_blank'
        }
    );
}

# ============================================================
# OPTIONAL: Webmin access for domain owners
# ============================================================

sub feature_webmin {
    my ($d, $all) = @_;
    # Grant domain owners access to this module
    return ( [ $module_name, { 'dom' => $d->{'dom'} } ] );
}

# ============================================================
# OPTIONAL: Backup & restore
# ============================================================

sub feature_backup {
    my ($d, $file) = @_;
    &$virtual_server::first_print("Backing up Microweber installation...");
    
    my $install_path = get_mw_install_path($d);
    if (-d $install_path) {
        my $cmd = "tar czf " . quotemeta($file) . " -C " . quotemeta($d->{'home'}) . " microweber";
        my $output = &backquote_logged("$cmd 2>&1");
        if ($?) {
            &$virtual_server::second_print("... backup failed");
            return 0;
        }
    }
    
    &$virtual_server::second_print("... done");
    return 1;
}

sub feature_restore {
    my ($d, $file) = @_;
    &$virtual_server::first_print("Restoring Microweber installation...");
    
    my $cmd = "tar xzf " . quotemeta($file) . " -C " . quotemeta($d->{'home'});
    my $output = &backquote_logged("$cmd 2>&1");
    if ($?) {
        &$virtual_server::second_print("... restore failed");
        return 0;
    }
    
    &$virtual_server::second_print("... done");
    return 1;
}

# ============================================================
# INTERNAL: Notify Laravel dashboard via webhook
# ============================================================

sub notify_laravel_dashboard {
    my ($event, $d) = @_;
    
    my $url = "$mw_dashboard_url/api/virtualmin/webhook";
    my $data = "event=$event&domain=" . &urlize($d->{'dom'}) .
               "&user=" . &urlize($d->{'user'}) .
               "&home=" . &urlize($d->{'home'});
    
    # Use Webmin's HTTP client
    my ($page, $error) = &http_download($url, undef, undef, undef, 0, 0, undef, undef, undef, 5, "POST", $data);
}
```

---

## Shell Scripts

### `scripts/install-microweber.sh`

```bash
#!/bin/bash
# Install Microweber on a domain
# Usage: install-microweber.sh <install_path> <shared_path> <public_html> <user> <group> <php_bin> <domain>

INSTALL_PATH="$1"
SHARED_PATH="$2"
PUBLIC_HTML="$3"
USER="$4"
GROUP="$5"
PHP_BIN="$6"
DOMAIN="$7"

set -e

# 1. Create installation directory
mkdir -p "$INSTALL_PATH"

# 2. Symlink installation (default) from shared source
# The MicroweberInstaller from shared-server-scripts handles this
# We call the Laravel dashboard's artisan command to do the actual install
cd "$INSTALL_PATH"

# 3. Run MW installer via the shared scripts PHP
sudo -u "$USER" "$PHP_BIN" "$SHARED_PATH/artisan" microweber:install \
    --path="$INSTALL_PATH" \
    --source="$SHARED_PATH" \
    --url="$DOMAIN" \
    --type=symlink \
    --db-driver=sqlite \
    2>&1

# 4. Symlink public_html → microweber/public
if [ -d "$PUBLIC_HTML" ] && [ ! -L "$PUBLIC_HTML" ]; then
    mv "$PUBLIC_HTML" "${PUBLIC_HTML}_old"
fi

if [ ! -L "$PUBLIC_HTML" ]; then
    ln -s "$INSTALL_PATH/public" "$PUBLIC_HTML"
    
    # Copy cgi-bin if it existed
    if [ -d "${PUBLIC_HTML}_old/cgi-bin" ]; then
        cp -r "${PUBLIC_HTML}_old/cgi-bin" "$INSTALL_PATH/public/cgi-bin"
    fi
fi

# 5. Fix ownership
chown -R "$USER:$GROUP" "$INSTALL_PATH"
chmod -R 755 "$INSTALL_PATH/storage"
chmod -R 755 "$INSTALL_PATH/public/storage" 2>/dev/null || true

echo "Microweber installed successfully for $DOMAIN"
```

### `scripts/uninstall-microweber.sh`

```bash
#!/bin/bash
# Remove Microweber from a domain
# Usage: uninstall-microweber.sh <install_path> <public_html>

INSTALL_PATH="$1"
PUBLIC_HTML="$2"

# 1. Remove public_html symlink
if [ -L "$PUBLIC_HTML" ]; then
    rm -f "$PUBLIC_HTML"
fi

# 2. Restore original public_html if backup exists
if [ -d "${PUBLIC_HTML}_old" ]; then
    mv "${PUBLIC_HTML}_old" "$PUBLIC_HTML"
else
    mkdir -p "$PUBLIC_HTML"
fi

# 3. Remove Microweber installation
if [ -d "$INSTALL_PATH" ]; then
    rm -rf "$INSTALL_PATH"
fi

echo "Microweber removed successfully"
```

---

## Configuration

### `config` (default values)

```
dashboard_url=https://localhost:8443
shared_path=/usr/share/microweber/latest
default_install_type=symlink
default_db_driver=sqlite
```

### `config.info` (Webmin UI field definitions)

```
dashboard_url=Laravel Dashboard URL,0
shared_path=Shared Microweber installation path,0
default_install_type=Default installation type,1,symlink-Symlink,standalone-Standalone
default_db_driver=Default database driver,1,sqlite-SQLite,mysql-MySQL
```

---

## Packaging

```bash
# Create .wbm package
cd /usr/libexec/webmin
tar cvzf /tmp/virtualmin-microweber.wbm.gz virtualmin-microweber

# Install via Webmin UI: Webmin → Webmin Configuration → Webmin Modules

# Or create RPM/DEB
cd /usr/libexec/webmin
perl makemodulerpm.pl virtualmin-microweber
# or
perl makemoduledeb.pl virtualmin-microweber
```

---

## Activation Steps

1. Copy plugin directory to Webmin modules path
2. Go to **Virtualmin → System Settings → Features and Plugins**
3. Check **"Microweber CMS Manager"** → Save
4. Edit any domain → Check **"Install Microweber CMS"** → Save
5. The `feature_setup()` function runs automatically
6. Domain menu shows **"Manage Microweber"** and **"Open Microweber Admin"** links

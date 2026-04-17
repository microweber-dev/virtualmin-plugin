# 05 — Microweber Installer Logic

> **Purpose**: Document how Microweber installations work — symlink vs standalone, database provisioning, PHP version handling — and what changes under Virtualmin.

---

## How PhyrePanel Installed Microweber

The core logic lived in `DomainIsCreatedListener::handle()` (280 lines). Here's the step-by-step flow:

### Step 1: Gate Check
```php
// Check if hosting plan has microweber in additional_services
if (!in_array('microweber', $findHostingPlan->additional_services)) {
    return;  // Skip — microweber not enabled for this plan
}
if ($findHostingPlan->default_server_application_type != 'apache_php') {
    return;  // Skip — only works with Apache + PHP
}
```

**Virtualmin equivalent**: The gate check is handled by Virtualmin itself — if the "Microweber CMS" feature is checked for the domain, `feature_setup()` runs. No code needed.

### Step 2: Determine Paths
```php
$installPath = $findDomain->domain_root . '/microweber';         // /home/user/microweber
$installPathPublicHtml = $findDomain->domain_public;              // /home/user/public_html
$installPathPublicForSymlink = $findDomain->domain_public . '/microweber/public';
```

**Virtualmin equivalent**:
```perl
my $install_path = $d->{'home'} . "/microweber";
my $public_html  = $d->{'home'} . "/public_html";
```

### Step 3: Determine PHP Version
```php
if (isset($findHostingPlan->default_server_application_settings['php_version'])) {
    $phpVersion = $findHostingPlan->default_server_application_settings['php_version'];
} else {
    $phpVersion = '8.3';  // fallback
}
$phpSbin = 'php' . $phpVersion;
```

**Virtualmin equivalent**:
```perl
# Virtualmin knows the PHP version assigned to the domain
my $php = &virtual_server::get_domain_php_command($d);
```

### Step 4: Create Database (if MySQL)
```php
if ($shouldCreateMysqlDatabase) {
    $databaseName = 'mw' . time();
    $hss = new HostingSubscriptionService($findDomain->hosting_subscription_id);
    $createDatabase = $hss->createDatabase($databaseName);
    $createDatabaseUser = $hss->createDatabaseUser(
        $createDatabase['data']['database_id'],
        $databaseUsername,
        $databaseUserPassword
    );
}
```

**Virtualmin equivalent** (via API from Laravel):
```php
$this->virtualmin->createDatabase($domain, 'mw' . time(), 'mysql');
// Virtualmin automatically grants the domain user access
```

Or from the Perl plugin:
```perl
# Use Virtualmin's API to create a database
&virtual_server::create_initial_database($d, "mw" . time(), "mysql");
```

### Step 5: Run MicroweberInstaller
```php
$install = new \MicroweberPackages\SharedServerScripts\MicroweberInstaller();
$install->setChownUser($findDomain->domain_username);
$install->enableChownAfterInstall();
$install->setPath($installPath);
$install->setSourcePath(config('microweber.sharedPaths.app'));
$install->setLanguage($installationLanguage);
$install->setAppUrl($domainForInstall);

if ($installationType == 'symlink') {
    $install->setSymlinkInstallation();
} else {
    $install->setStandaloneInstallation();
}

$install->setDatabaseDriver($dbDriver);
// ... set DB credentials ...
$install->setAdminEmail($username . '@' . $emailDomain);
$install->setAdminUsername($username);
$install->setAdminPassword(Str::random(8));
$install->setPhpSbin($phpSbin);

$status = $install->run();
```

**This does NOT change** — `MicroweberInstaller` from `microweber-packages/shared-server-scripts` works the same regardless of hosting panel. The only change is **how we get the input parameters**.

### Step 6: Public HTML Symlink
```php
// Rename existing public_html → public_html_old
rename($installPathPublicHtml, $installPathPublicHtml . '_old');

// Symlink microweber/public → public_html
symlink($installPath . '/public', $installPathPublicHtml);

// Copy cgi-bin from old public_html
if (is_dir($installPathPublicHtml . '_old/cgi-bin')) {
    rename($installPathPublicHtml . '_old/cgi-bin', $installPath . '/public/cgi-bin');
}
```

**Virtualmin note**: This stays the same. The shell script handles this. Virtualmin doesn't care about the symlink inside the home directory as long as `public_html` exists.

### Step 7: Post-Install
```php
// Apply whitelabel settings
$whitelabelApply = new MicroweberWhitelabelWebsiteApply();
$whitelabelApply->setWebPath($installPath);
$whitelabelApply->setSharedPath($sharedAppPath);
$whitelabelApply->apply();

// Save installation record
$findInstallation = new MicroweberInstallation();
$findInstallation->domain_id = $findDomain->id;
$findInstallation->installation_path = $installPath;
$findInstallation->app_version = 'latest';
$findInstallation->installation_type = 'symlink';
$findInstallation->save();

// Apply env vars
$envJob = new UpdateEnvVarsToWebsites();
$envJob->setInstallationId($findInstallation->id);
$envJob->handle();
```

**Change**: `domain_id` becomes `domain_name` (string) since we no longer have a `domains` table.

---

## Installation Types

### Symlink (Default)

```
/usr/share/microweber/latest/          ← Shared source (read-only)
    ├── vendor/
    ├── src/
    ├── ...
    
/home/user/microweber/                 ← Per-domain installation
    ├── config/microweber.php          ← Domain-specific config
    ├── storage/                       ← Domain-specific data
    ├── userfiles/                     ← Domain-specific uploads
    ├── public/                        ← Served via Apache
    │   ├── index.php → ../../shared/public/index.php (symlink)
    │   ├── cgi-bin/                   ← PHP CGI wrappers
    │   └── storage → ../storage/app/public (symlink)
    └── .env                           ← Domain-specific env

/home/user/public_html → /home/user/microweber/public  (SYMLINK)
```

**Benefits**: Saves ~200MB per installation. Updates apply to all sites at once.
**Risks**: Breaking change in shared source affects all sites.

### Standalone

```
/home/user/microweber/                 ← Full copy of MW
    ├── vendor/                        ← Full vendor directory
    ├── src/
    ├── config/
    ├── storage/
    ├── userfiles/
    ├── public/
    └── .env

/home/user/public_html → /home/user/microweber/public  (SYMLINK)
```

**Benefits**: Each site is independent. Updates are per-site.
**Risks**: Uses much more disk space. Manual updates per site.

---

## Database Provisioning Under Virtualmin

### SQLite (Default)

```
/home/user/microweber/storage/database.sqlite
```

- No external setup needed
- Installed automatically by `MicroweberInstaller`
- Permissions set by chown to domain user

### MySQL

Virtualmin manages MySQL per-domain:

```bash
# CLI equivalent of what the API does
virtualmin create-database --domain example.com --name mw_example --type mysql
```

Virtualmin automatically:
- Creates the database
- Grants the domain's MySQL user access
- The domain user's MySQL password is known to Virtualmin

**Getting credentials**:
```php
// The domain user's MySQL credentials
$domain = $this->virtualmin->getDomain('example.com');
$mysqlUser = $domain['values']['mysql_user'][0];     // e.g., "example"
$mysqlPass = $domain['values']['mysql_password'][0];  // domain MySQL password
```

---

## PHP Version Handling

### PhyrePanel (Old)
- Stored in `HostingPlan::default_server_application_settings['php_version']`
- PHP binary resolved as `/usr/bin/php{version}` (e.g., `php8.3`)
- CGI wrapper created in `public_html/cgi-bin/php`

### Virtualmin (New)
- PHP version set per domain in Virtualmin
- Virtualmin manages PHP CGI/FCGID processes per domain (configured over FPM for performance)
- PHP version queryable via API: `virtualmin list-php-versions --domain example.com`
- CGI wrappers managed by Virtualmin
- No need for our plugin to handle PHP version selection

```perl
# In the plugin, get PHP binary
my $php = &virtual_server::get_domain_php_command($d);
# Returns full path like /usr/bin/php8.3
```

---

## Shared Source Management

The shared Microweber source at `/usr/share/microweber/latest` is managed entirely by the **Laravel dashboard** via the `DownloadMicroweber` job. This does NOT change:

```
/usr/share/microweber/
└── latest/
    ├── artisan
    ├── composer.json
    ├── config/
    ├── public/
    ├── src/
    ├── vendor/
    ├── Modules/        ← Downloaded MW modules
    └── Templates/      ← Downloaded MW templates
```

The download process:
1. `MicroweberComposerClientHelper` creates authenticated composer client
2. `MicroweberDownloader` downloads core from `microweberapi.com`
3. `MicroweberModuleConnectorsDownloader` downloads modules
4. `MicroweberTemplatesDownloader` downloads templates
5. `microweber:reinstall-installations` artisan command re-symlinks all sites

---

## Migration: What Changes vs What Stays

| Aspect | Changes? | Details |
|--------|----------|---------|
| `MicroweberInstaller` class | ❌ No | Same shared-server-scripts package |
| Symlink vs standalone logic | ❌ No | Same installer options |
| Database creation | ✅ Yes | Virtualmin API instead of HostingSubscriptionService |
| PHP version detection | ✅ Yes | Virtualmin API instead of HostingPlan settings |
| User/permissions detection | ✅ Yes | From `$d` hash (plugin) or API (Laravel) |
| Path resolution | ✅ Yes | From Virtualmin domain data instead of Domain model |
| Post-install whitelabel | ❌ No | Same shared-server-scripts |
| Post-install env vars | ❌ No | Same job |
| Shared source download | ❌ No | Same DownloadMicroweber job |
| Installation record | ⚠️ Minor | `domain_id` → `domain_name` |
| CGI wrapper creation | ✅ Removed | Virtualmin handles PHP execution mode |

# 04 — Domain Lifecycle: Event Flow Across Both Components

> **Purpose**: Map how domain create/delete/modify events flow through the Virtualmin plugin and the Laravel dashboard.

---

## Overview

In **PhyrePanel**, domain lifecycle events were handled entirely within Laravel via Eloquent model boot hooks and Laravel events (`DomainIsCreated`, `DomainIsDeleted`, `DomainIsChanged`).

In **Virtualmin**, the flow is:

```
User Action in Virtualmin UI / CLI
        │
        ▼
┌──────────────────────────┐
│  Virtualmin Core          │
│  (creates domain, user,   │
│   Apache config, etc.)     │
└──────────┬───────────────┘
           │
           ▼
┌──────────────────────────┐
│  virtual_feature.pl       │
│  (our plugin hooks)       │
│                           │
│  feature_setup()          │─── Domain Created
│  feature_delete()         │─── Domain Deleted
│  feature_modify()         │─── Domain Modified
│  feature_disable()        │─── Domain Suspended
│  feature_enable()         │─── Domain Unsuspended
│  feature_backup()         │─── Domain Backup
│  feature_restore()        │─── Domain Restore
└──────────┬───────────────┘
           │
           ▼
┌──────────────────────────┐
│  Shell Script / Webhook   │
│  → Laravel Dashboard API  │
└──────────┬───────────────┘
           │
           ▼
┌──────────────────────────┐
│  Laravel:                 │
│  MicroweberInstallation   │
│  Service                  │
│                           │
│  onDomainCreated()        │
│  onDomainDeleted()        │
│  onDomainModified()       │
└──────────────────────────┘
```

---

## Event: Domain Created

### PhyrePanel (Old)

1. User creates `HostingSubscription` via Filament
2. `HostingSubscription::creating()` → `CreateLinuxWebUser` → creates Linux user
3. `HostingSubscription::created()` → creates `Domain` record
4. `Domain::created()` → sets paths, configures Apache vhost, fires `DomainIsCreated`
5. `DomainIsCreatedListener::handle()` → checks hosting plan for `'microweber'` in `additional_services` → runs `MicroweberInstaller` → creates `MicroweberInstallation` record

### Virtualmin (New)

1. User creates Virtual Server in Virtualmin UI or via CLI: `virtualmin create-domain --domain example.com --plan "Microweber Plan"`
2. Virtualmin creates: Linux user, home directory, Apache vhost, DNS zone, MySQL user
3. If "Microweber CMS" feature is checked → calls `feature_setup($d)` in our plugin
4. `feature_setup()`:
   - Gets domain details from `$d` hash (user, home, domain name)
   - Runs `scripts/install-microweber.sh` as the domain user
   - Sends webhook to Laravel dashboard: `POST /api/virtualmin/webhook?event=installed&domain=...`
5. Laravel `VirtualminWebhookController`:
   - Receives webhook
   - Calls `MicroweberInstallationService::onDomainCreated()`
   - Creates `MicroweberInstallation` record
   - Applies whitelabel, env vars

### Sequence Diagram

```mermaid
sequenceDiagram
    actor Admin
    participant VM as Virtualmin
    participant Plugin as virtualmin-microweber
    participant Script as install-microweber.sh
    participant Laravel as Laravel Dashboard
    participant DB as Dashboard DB

    Admin->>VM: Create Virtual Server
    VM->>VM: Create Linux user
    VM->>VM: Create home dir
    VM->>VM: Configure Apache
    VM->>VM: Setup DNS, SSL
    VM->>Plugin: feature_setup($domain)
    Plugin->>Script: Run install script
    Script->>Script: Symlink MW from shared
    Script->>Script: Set permissions
    Script-->>Plugin: Installation complete
    Plugin->>Laravel: POST /api/virtualmin/webhook
    Laravel->>Laravel: MicroweberInstallationService::onDomainCreated()
    Laravel->>DB: Create MicroweberInstallation record
    Laravel->>Laravel: Apply whitelabel & env vars
    Laravel-->>Plugin: HTTP 200 OK
    Plugin-->>VM: feature_setup complete
    VM-->>Admin: Domain created successfully
```

---

## Event: Domain Deleted

### PhyrePanel (Old)

1. `HostingSubscription::deleting()` → `userdel` + `rm -rf /home/user`
2. `Domain::deleting()` → `ShellApi::safeDelete()`
3. `Domain::deleted()` → `ApacheBuild::dispatch()`, fires `DomainIsDeleted`
4. `DomainIsDeletedListener::handle()` → runs `MicroweberScanner` to clean up stale records

### Virtualmin (New)

1. User deletes Virtual Server in Virtualmin UI or CLI
2. Virtualmin calls `feature_delete($d)` in our plugin **before** removing files
3. `feature_delete()`:
   - Runs `scripts/uninstall-microweber.sh` (remove symlink, restore public_html)
   - Sends webhook: `POST /api/virtualmin/webhook?event=deleted&domain=...`
4. Laravel removes `MicroweberInstallation` record
5. Virtualmin then removes the user, home directory, Apache config, DNS, etc.

### Sequence Diagram

```mermaid
sequenceDiagram
    actor Admin
    participant VM as Virtualmin
    participant Plugin as virtualmin-microweber
    participant Script as uninstall-microweber.sh
    participant Laravel as Laravel Dashboard
    participant DB as Dashboard DB

    Admin->>VM: Delete Virtual Server
    VM->>Plugin: feature_delete($domain)
    Plugin->>Script: Run uninstall script
    Script->>Script: Remove symlink
    Script->>Script: Restore public_html
    Script-->>Plugin: Cleanup complete
    Plugin->>Laravel: POST /api/virtualmin/webhook (event=deleted)
    Laravel->>DB: Delete MicroweberInstallation
    Laravel-->>Plugin: HTTP 200 OK
    Plugin-->>VM: feature_delete complete
    VM->>VM: Delete user, home, Apache, DNS
    VM-->>Admin: Domain deleted
```

---

## Event: Domain Modified

### PhyrePanel (Old)

1. `Domain::saved()` → rebuilds Apache vhost, runs SSL
2. `DomainIsChangedListener::handle()` → clears MW cache

### Virtualmin (New)

1. Admin modifies domain (rename, change PHP version, etc.)
2. Virtualmin calls `feature_modify($d, $old_d)` if implemented
3. Plugin sends webhook: `event=modified`
4. Laravel clears MW cache for that installation

---

## Event: Domain Suspended / Unsuspended

### PhyrePanel (Old)
- Sets `Domain::STATUS_SUSPENDED`, changes Apache vhost to point to suspended page

### Virtualmin (New)
- Virtualmin has built-in domain disable/enable
- Calls `feature_disable($d)` / `feature_enable($d)`
- Plugin can optionally clear MW cache or adjust symlinks

---

## Event: Backup / Restore

### PhyrePanel (Old)
- Custom `Backup` model, `HostingSubscriptionBackup`, `MicroweberBackupConfig`

### Virtualmin (New)
- Virtualmin calls `feature_backup($d, $file)` / `feature_restore($d, $file)`
- Plugin creates tar archive of the MW installation directory
- `MicroweberBackupConfig::$excludePaths` logic moves to the shell script:
  ```bash
  tar czf "$file" \
    --exclude='storage/framework/cache' \
    --exclude='storage/framework/views' \
    --exclude='userfiles/cache' \
    --exclude='userfiles/media/thumbnails' \
    --exclude='storage/framework/sessions' \
    --exclude='storage/cache' \
    -C "$home" microweber
  ```

---

## Webhook Security

The webhook endpoint must be secured:

### Option A: Shared API Key

```php
// .env
VIRTUALMIN_WEBHOOK_KEY=a_random_secure_key_here

// Middleware: app/Http/Middleware/ValidateWebhookKey.php
public function handle($request, Closure $next)
{
    $key = $request->header('X-Webhook-Key') ?? $request->input('api_key');
    if ($key !== config('virtualmin.webhook_key')) {
        return response()->json(['error' => 'Unauthorized'], 401);
    }
    return $next($request);
}
```

Plugin sends:
```perl
my $data = "event=$event&domain=..." . "&api_key=" . $config{'webhook_key'};
```

### Option B: IP Restriction

```php
// Only allow requests from localhost (same server)
public function handle($request, Closure $next)
{
    if (!in_array($request->ip(), ['127.0.0.1', '::1'])) {
        return response()->json(['error' => 'Forbidden'], 403);
    }
    return $next($request);
}
```

### Option C: Direct Database Access

Instead of webhooks, the Perl plugin can write directly to the Laravel app's database:

```perl
use DBI;
my $dbh = DBI->connect("dbi:SQLite:dbname=/path/to/laravel/database/database.sqlite");
$dbh->do("INSERT INTO microweber_installations (domain_name, installation_path, ...) VALUES (?, ?)", 
         undef, $domain, $install_path);
```

**Recommendation**: Use webhooks (Option A or B) for cleaner separation of concerns. Direct DB access is simpler but creates tight coupling.

---

## Alternative: No Webhook — Polling/Scanning

Instead of webhooks, the Laravel dashboard could periodically scan for changes:

```php
// Scheduled command: every 5 minutes
Schedule::command('microweber:scan-installations')->everyFiveMinutes();
```

This would use the existing `MicroweberScanner` action to detect new/removed installations by scanning `/home/*/microweber/config/microweber.php`.

**Pros**: Simpler, no webhook infrastructure needed
**Cons**: Up to 5 minute delay before the dashboard reflects changes

---

## Migration Mapping: Events

| PhyrePanel Event | Virtualmin Hook | Laravel Handler |
|-----------------|-----------------|-----------------|
| `DomainIsCreated` | `feature_setup()` | `onDomainCreated()` |
| `DomainIsDeleted` | `feature_delete()` | `onDomainDeleted()` |
| `DomainIsChanged` | `feature_modify()` | `onDomainModified()` |
| `Domain::STATUS_SUSPENDED` | `feature_disable()` | (optional) |
| `Domain::STATUS_ACTIVE` (re-enable) | `feature_enable()` | (optional) |
| Backup triggered | `feature_backup()` | N/A (handled in plugin) |
| Restore triggered | `feature_restore()` | N/A (handled in plugin) |

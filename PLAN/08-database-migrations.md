# 08 — Database Migrations

> **Purpose**: Define the database schema changes needed for the migration from PhyrePanel to Virtualmin.

---

## Current Schema: `microweber_installations` (Keep & Modify)

### Old Migration (PhyrePanel)

```php
Schema::create('microweber_installations', function (Blueprint $table) {
    $table->id();
    $table->bigInteger('domain_id')->nullable();          // ← FK to PhyrePanel 'domains' table
    $table->string('app_version')->nullable();
    $table->string('installation_type')->nullable();       // symlink | standalone
    $table->string('installation_path')->nullable();
    $table->string('template')->nullable();
    $table->string('template_screenshot_url')->nullable();
    $table->string('db_version')->nullable();
    $table->string('db_engine')->nullable();
    $table->string('db_host')->nullable();
    $table->string('db_port')->nullable();
    $table->string('db_name')->nullable();
    $table->string('db_user')->nullable();
    $table->string('db_password')->nullable();
    $table->string('db_prefix')->nullable();
    $table->string('admin_email')->nullable();
    $table->string('admin_password')->nullable();
    $table->string('admin_username')->nullable();
    $table->string('admin_first_name')->nullable();
    $table->string('admin_last_name')->nullable();
    $table->timestamps();
});
```

### New Migration

```php
<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Modify existing table
        Schema::table('microweber_installations', function (Blueprint $table) {

            // Add new columns for Virtualmin integration
            $table->string('domain_name')->nullable()->after('id');          // Domain name (replaces domain_id)
            $table->string('system_username')->nullable()->after('domain_name'); // Linux user owning this domain
            $table->string('home_directory')->nullable()->after('system_username'); // /home/username
            $table->string('status')->default('active')->after('home_directory'); // active, disabled, error

            // Index for quick lookups
            $table->index('domain_name');
            $table->index('system_username');
            $table->index('status');
        });

        // Migrate data: copy domain name from old relation
        // This runs after the column additions
        DB::statement("
            UPDATE microweber_installations 
            SET domain_name = (
                SELECT domain FROM domains WHERE domains.id = microweber_installations.domain_id
            )
            WHERE domain_id IS NOT NULL
        ");
    }

    public function down(): void
    {
        Schema::table('microweber_installations', function (Blueprint $table) {
            $table->dropIndex(['domain_name']);
            $table->dropIndex(['system_username']);
            $table->dropIndex(['status']);
            $table->dropColumn(['domain_name', 'system_username', 'home_directory', 'status']);
        });
    }
};
```

### Post-Migration: Drop Old Column

A separate migration to drop `domain_id` after data migration is confirmed:

```php
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('microweber_installations', function (Blueprint $table) {
            $table->dropColumn('domain_id');
        });
    }

    public function down(): void
    {
        Schema::table('microweber_installations', function (Blueprint $table) {
            $table->bigInteger('domain_id')->nullable()->after('id');
        });
    }
};
```

---

## Tables to DROP (PhyrePanel-specific)

These tables are managed by PhyrePanel and will **not exist** in the Virtualmin setup. Create a cleanup migration:

```php
return new class extends Migration
{
    public function up(): void
    {
        $tables = [
            'domains',
            'domain_ssl_certificates',
            'hosting_subscriptions',
            'hosting_subscription_backups',
            'hosting_subscription_ftp_accounts',
            'hosting_plans',
            'customers',
            'databases',
            'database_users',
            'backups',
            'cron_jobs',
            'file_items',
            'git_repositories',
            'git_ssh_keys',
            'phyre_servers',
            'remote_backup_servers',
            'remote_database_servers',
            'api_keys',
            'modules',
            'php_my_admin_s_s_o_tokens',
        ];

        foreach ($tables as $table) {
            if (Schema::hasTable($table)) {
                Schema::drop($table);
            }
        }
    }
};
```

> ⚠️ **WARNING**: Only run this migration on a fresh Virtualmin setup. If migrating live data, back up everything first.

---

## New Table: `virtualmin_webhook_logs` (Optional)

Track webhook events for debugging:

```php
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('virtualmin_webhook_logs', function (Blueprint $table) {
            $table->id();
            $table->string('event');              // installed, deleted, modified
            $table->string('domain');
            $table->string('user')->nullable();
            $table->string('home')->nullable();
            $table->json('payload')->nullable();   // Full webhook payload
            $table->string('status');              // success, failed
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['domain', 'event']);
            $table->index('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('virtualmin_webhook_logs');
    }
};
```

---

## New Table: `microweber_settings` (If not using `outerweb/filament-settings`)

If the project stops using the `outerweb/filament-settings` package, MW settings need their own table:

```php
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('microweber_settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->text('value')->nullable();
            $table->timestamps();
        });
    }
};
```

**Recommendation**: Keep using `outerweb/filament-settings` — it already works and the Filament pages are built for it.

---

## Updated Model: `MicroweberInstallation`

```php
<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MicroweberInstallation extends Model
{
    protected $fillable = [
        'domain_name',           // ← NEW: replaces domain_id
        'system_username',       // ← NEW: Linux user
        'home_directory',        // ← NEW: /home/username
        'status',                // ← NEW: active/disabled/error
        'app_version',
        'installation_type',     // symlink | standalone
        'installation_path',
        'template',
        'template_screenshot_url',
        'db_version',
        'db_engine',
        'db_host',
        'db_port',
        'db_name',
        'db_user',
        'db_password',
        'db_prefix',
        'admin_email',
        'admin_password',
        'admin_username',
        'admin_first_name',
        'admin_last_name',
    ];

    protected $hidden = [
        'db_password',
        'admin_password',
    ];

    protected $casts = [
        'status' => 'string',
    ];

    // ============================================================
    // Scopes
    // ============================================================

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeForDomain($query, string $domain)
    {
        return $query->where('domain_name', $domain);
    }

    public function scopeForUser($query, string $username)
    {
        return $query->where('system_username', $username);
    }

    // ============================================================
    // Accessors
    // ============================================================

    public function getTemplateAttribute($value): string
    {
        return $value ?: 'Default';
    }

    public function getPublicPathAttribute(): string
    {
        return $this->installation_path . '/public';
    }

    public function getStoragePathAttribute(): string
    {
        return $this->installation_path . '/storage';
    }

    public function getAdminUrlAttribute(): string
    {
        return "https://{$this->domain_name}/admin";
    }

    public function getFrontendUrlAttribute(): string
    {
        return "https://{$this->domain_name}";
    }
}
```

---

## Migration Order

Run migrations in this order:

```
1. xxxx_xx_xx_add_virtualmin_columns_to_microweber_installations.php
   → Adds domain_name, system_username, home_directory, status columns
   
2. xxxx_xx_xx_migrate_domain_data.php (Optional — only if migrating from live PhyrePanel)
   → Copies domain names from old domains table to new column
   
3. xxxx_xx_xx_drop_domain_id_column.php
   → Drops the old domain_id foreign key
   
4. xxxx_xx_xx_drop_phyre_tables.php
   → Drops all PhyrePanel-specific tables
   
5. xxxx_xx_xx_create_virtualmin_webhook_logs.php (Optional)
   → Creates webhook log table
```

---

## Migration Commands

```bash
# Generate migrations
php artisan make:migration add_virtualmin_columns_to_microweber_installations
php artisan make:migration drop_domain_id_from_microweber_installations
php artisan make:migration drop_phyre_panel_tables
php artisan make:migration create_virtualmin_webhook_logs_table

# Run migrations
php artisan migrate

# Check status
php artisan migrate:status
```

---

## Data Migration (if moving from live PhyrePanel)

If there's existing data to preserve:

```php
// Run as a one-time artisan command
Artisan::command('migrate:phyre-to-virtualmin', function () {
    $installations = DB::table('microweber_installations')
        ->join('domains', 'domains.id', '=', 'microweber_installations.domain_id')
        ->join('hosting_subscriptions', 'hosting_subscriptions.id', '=', 'domains.hosting_subscription_id')
        ->select([
            'microweber_installations.*',
            'domains.domain as domain_name',
            'hosting_subscriptions.system_username',
            'domains.home_root as home_directory',
        ])
        ->get();

    foreach ($installations as $inst) {
        DB::table('microweber_installations')
            ->where('id', $inst->id)
            ->update([
                'domain_name' => $inst->domain_name,
                'system_username' => $inst->system_username,
                'home_directory' => $inst->home_directory,
                'status' => 'active',
            ]);
    }

    $this->info("Migrated {$installations->count()} installations");
});
```

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * Drop every table the old PhyrePanel module owned.
 *
 * On a fresh Virtualmin install none of these exist, so the migration
 * is a no-op. It matters only for databases forked forward from a
 * PhyrePanel deployment, where these tables are load-bearing for the
 * panel the project has stopped using. Carrying them along indefinitely
 * risks ORM code or ad-hoc queries rediscovering them by accident.
 *
 * Each DROP is guarded by Schema::hasTable so the migration is safe
 * to re-run and safe on any subset of legacy state.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Ordered so FK-holding children are dropped before their parents.
        // In practice Schema::drop() on MySQL disables FK checks for the
        // statement, but we keep the order deliberate for clarity and
        // for SQLite where constraints can get in the way.
        $tables = [
            // Panel entities (drop children first)
            'domain_ssl_certificates',
            'hosting_subscription_backups',
            'hosting_subscription_ftp_accounts',
            'domains',
            'hosting_subscriptions',
            'hosting_plans',
            'customers',

            // Databases managed by the old panel
            'database_users',
            'databases',

            // Misc panel tables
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

    public function down(): void
    {
        // Intentionally a no-op. Re-creating the PhyrePanel schema
        // would require dozens of columns of legacy shape; anyone
        // who truly needs them should restore from backup.
    }
};

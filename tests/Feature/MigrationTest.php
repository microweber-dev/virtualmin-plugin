<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Schema validation for the Phase 5 migrations.
 *
 * The contract enforced here is what every other layer (the
 * MicroweberInstallation model, the webhook handler, the Filament
 * Domains page, the scan command) silently relies on. If the schema
 * drifts out from under those callers we want a fast, descriptive
 * failure here — not a runtime KeyError on a Filament page that the
 * operator only finds by clicking around.
 *
 * Validates both Virtualmin tables:
 *
 *   - microweber_installations: 22 columns, status default 'active',
 *     unique(domain_name), indexes on system_username and status,
 *     no PhyrePanel-era domain_id column.
 *   - virtualmin_webhook_logs: 11 columns including source_ip and
 *     payload, with the (domain, event) compound index plus the
 *     created_at and status singletons.
 */
class MigrationTest extends TestCase
{
    use RefreshDatabase;

    // ----------------------------------------------------------------
    // Tables
    // ----------------------------------------------------------------

    public function test_both_virtualmin_tables_exist_after_migrate(): void
    {
        $this->assertTrue(Schema::hasTable('microweber_installations'));
        $this->assertTrue(Schema::hasTable('virtualmin_webhook_logs'));
    }

    public function test_no_legacy_phyrepanel_tables_remain(): void
    {
        // Sanity-check a representative sample. Full list is in
        // 2026_04_17_000003_drop_phyrepanel_tables.
        foreach ([
            'domains',
            'hosting_subscriptions',
            'hosting_plans',
            'phyre_servers',
            'php_my_admin_s_s_o_tokens',
        ] as $table) {
            $this->assertFalse(
                Schema::hasTable($table),
                "Legacy PhyrePanel table {$table} should have been dropped."
            );
        }
    }

    // ----------------------------------------------------------------
    // microweber_installations
    // ----------------------------------------------------------------

    public function test_microweber_installations_has_every_required_column(): void
    {
        $expected = [
            'id',
            'domain_name',
            'system_username',
            'home_directory',
            'status',
            'installation_path',
            'installation_type',
            'app_version',
            'template',
            'template_screenshot_url',
            'db_engine',
            'db_host',
            'db_port',
            'db_name',
            'db_user',
            'db_prefix',
            'admin_email',
            'admin_username',
            'admin_first_name',
            'admin_last_name',
            'created_at',
            'updated_at',
        ];

        foreach ($expected as $column) {
            $this->assertTrue(
                Schema::hasColumn('microweber_installations', $column),
                "microweber_installations.{$column} is missing"
            );
        }

        // Pin the count so an accidental column addition shows up
        // here as a deliberate decision, not silent drift.
        $this->assertCount(
            count($expected),
            Schema::getColumnListing('microweber_installations'),
        );
    }

    public function test_microweber_installations_does_not_have_legacy_domain_id(): void
    {
        $this->assertFalse(
            Schema::hasColumn('microweber_installations', 'domain_id'),
            'domain_id (PhyrePanel-era FK) should not exist on the Virtualmin schema.'
        );
    }

    public function test_microweber_installations_does_not_persist_secrets(): void
    {
        // Passwords are generated per-install and intentionally not
        // stored long-term. If somebody reintroduces these columns the
        // model's $hidden + the webhook payload need to be revisited.
        $this->assertFalse(Schema::hasColumn('microweber_installations', 'admin_password'));
        $this->assertFalse(Schema::hasColumn('microweber_installations', 'db_password'));
    }

    public function test_microweber_installations_status_defaults_to_active(): void
    {
        // Insert a row with no status and verify the DB-side default
        // landed it in 'active' — the model relies on this.
        DB::table('microweber_installations')->insert([
            'domain_name'       => 'defaultcheck.test',
            'system_username'   => 'defaultcheck',
            'home_directory'    => '/home/defaultcheck',
            'installation_path' => '/home/defaultcheck/microweber',
            'created_at'        => now(),
            'updated_at'        => now(),
        ]);

        $row = DB::table('microweber_installations')
            ->where('domain_name', 'defaultcheck.test')
            ->first();

        $this->assertSame('active', $row->status);
    }

    public function test_microweber_installations_indexes_match_design(): void
    {
        $indexes = $this->indexNames('microweber_installations');

        // Names follow Laravel's auto-naming convention.
        $this->assertContains('microweber_installations_domain_name_unique', $indexes);
        $this->assertContains('microweber_installations_system_username_index', $indexes);
        $this->assertContains('microweber_installations_status_index', $indexes);
    }

    // ----------------------------------------------------------------
    // virtualmin_webhook_logs
    // ----------------------------------------------------------------

    public function test_virtualmin_webhook_logs_has_every_required_column(): void
    {
        $expected = [
            'id',
            'event',
            'domain',
            'user',
            'home',
            'source_ip',
            'payload',
            'status',
            'error',
            'created_at',
            'updated_at',
        ];

        foreach ($expected as $column) {
            $this->assertTrue(
                Schema::hasColumn('virtualmin_webhook_logs', $column),
                "virtualmin_webhook_logs.{$column} is missing"
            );
        }

        $this->assertCount(
            count($expected),
            Schema::getColumnListing('virtualmin_webhook_logs'),
        );
    }

    public function test_virtualmin_webhook_logs_indexes_match_design(): void
    {
        $indexes = $this->indexNames('virtualmin_webhook_logs');

        // Compound (domain, event) plus singleton created_at and status.
        $this->assertContains('virtualmin_webhook_logs_domain_event_index', $indexes);
        $this->assertContains('virtualmin_webhook_logs_created_at_index', $indexes);
        $this->assertContains('virtualmin_webhook_logs_status_index', $indexes);
    }

    // ----------------------------------------------------------------
    // Helpers
    // ----------------------------------------------------------------

    /**
     * Pull index names directly from sqlite's master table — bypasses
     * Doctrine DBAL so the test works with Laravel's default sqlite
     * connection without the optional dep.
     *
     * @return array<int, string>
     */
    protected function indexNames(string $table): array
    {
        $rows = DB::select(
            "SELECT name FROM sqlite_master WHERE type='index' AND tbl_name=? AND name NOT LIKE 'sqlite_%'",
            [$table],
        );

        return array_map(static fn ($r) => $r->name, $rows);
    }
}

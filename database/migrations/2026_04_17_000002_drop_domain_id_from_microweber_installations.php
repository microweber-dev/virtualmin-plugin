<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drop the legacy `domain_id` column from `microweber_installations`.
 *
 * On a fresh install this migration is a no-op because the Virtualmin
 * schema created by 2026_04_17_000001 never adds `domain_id`. The
 * column only exists on databases that were provisioned by the old
 * PhyrePanel migration, where it was a foreign key to the `domains`
 * table. Virtualmin identifies installations by `domain_name` (string)
 * instead, so `domain_id` is dead weight after the upgrade.
 *
 * Guarded with Schema::hasColumn so `php artisan migrate` is safe to
 * run on either a fresh Virtualmin database or on a database migrated
 * forward from PhyrePanel.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('microweber_installations')) {
            return;
        }

        if (Schema::hasColumn('microweber_installations', 'domain_id')) {
            Schema::table('microweber_installations', function (Blueprint $table): void {
                $table->dropColumn('domain_id');
            });
        }
    }

    public function down(): void
    {
        // Intentionally a no-op: re-adding the legacy foreign key would
        // reintroduce the coupling to the PhyrePanel `domains` table we
        // just finished removing.
    }
};

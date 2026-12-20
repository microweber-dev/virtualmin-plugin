<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drop the legacy `domain_id` column from `microweber_installations`.
 *
 * On a fresh install this migration is a no-op because
 * 2026_04_17_000001 never adds `domain_id`. The column only exists
 * on databases upgraded from an older schema, where it was a foreign
 * key to a `domains` table. Installations are identified by
 * `domain_name` (string), so `domain_id` is unused after the upgrade.
 *
 * Guarded with Schema::hasColumn so `php artisan migrate` is safe
 * on a fresh database and on one that still has the column.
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
        // Intentionally a no-op: re-adding the foreign key would
        // couple installations back to a `domains` table this
        // schema does not own.
    }
};

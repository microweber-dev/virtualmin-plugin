<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Create the microweber_installations table with the Virtualmin-era
 * schema.
 *
 * The migration plan (PLAN/08) originally described this as "add
 * columns to the existing PhyrePanel table". In this greenfield
 * repository there is no PhyrePanel table to mutate, so the four
 * Virtualmin fields (domain_name, system_username, home_directory,
 * status) are created up-front alongside the Microweber install
 * metadata that the MicroweberInstallationService and the Filament
 * installation resource both depend on.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('microweber_installations', function (Blueprint $table): void {
            $table->id();

            // --- Virtualmin identity (the four columns this task names) ---
            $table->string('domain_name');
            $table->string('system_username');
            $table->string('home_directory');
            $table->string('status')->default('active'); // active | disabled | error

            // --- Microweber install metadata ---
            $table->string('installation_path');
            $table->string('installation_type')->nullable(); // symlink | standalone
            $table->string('app_version')->nullable();

            // --- Presentation ---
            $table->string('template')->nullable();
            $table->string('template_screenshot_url')->nullable();

            // --- Database (non-secret fields only) ---
            $table->string('db_engine')->nullable();
            $table->string('db_host')->nullable();
            $table->string('db_port')->nullable();
            $table->string('db_name')->nullable();
            $table->string('db_user')->nullable();
            $table->string('db_prefix')->nullable();

            // --- Admin contact (password deliberately not persisted) ---
            $table->string('admin_email')->nullable();
            $table->string('admin_username')->nullable();
            $table->string('admin_first_name')->nullable();
            $table->string('admin_last_name')->nullable();

            $table->timestamps();

            // Indices for the lookups MicroweberInstallationService and
            // the Filament list screen perform on hot paths.
            $table->unique('domain_name');
            $table->index('system_username');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('microweber_installations');
    }
};

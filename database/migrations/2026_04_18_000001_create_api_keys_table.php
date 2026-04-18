<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Re-introduces PhyrePanel's `api_keys` table in the Virtualmin
 * dashboard. Same columns, same semantics: a key/secret pair plus
 * optional comma-separated IP allowlist. Consumed by
 * `App\Http\Middleware\ApiKeyMiddleware`.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('api_keys', function (Blueprint $table) {
            $table->id();
            $table->string('name')->default('default');
            $table->string('api_key', 64)->unique();
            $table->string('api_secret', 128);
            $table->boolean('enable_whitelisted_ips')->default(false);
            $table->text('whitelisted_ips')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('api_keys');
    }
};

<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Optional per-webhook audit log.
 *
 * When a drift shows up between what Virtualmin thinks is installed and
 * what the dashboard recorded, this table is the quickest way to find
 * "did the webhook arrive at all / did it fail verification / did the
 * handler throw?". It is deliberately lightweight — one row per inbound
 * webhook, the raw payload kept as JSON, a status, and any error — and
 * is trimmed by a future scheduled task rather than kept forever.
 *
 * Nothing else in the codebase reads from this table; it's purely
 * observability. Dropping it would lose audit history but not break
 * any functional path.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::create('virtualmin_webhook_logs', function (Blueprint $table): void {
            $table->id();

            // Event metadata copied out of the payload for cheap indexing.
            $table->string('event');               // installed | deleted | modified | enabled | disabled
            $table->string('domain');
            $table->string('user')->nullable();
            $table->string('home')->nullable();
            $table->string('source_ip', 45)->nullable();  // IPv4 / IPv6

            // Full JSON body as received, for post-hoc diagnosis.
            $table->json('payload')->nullable();

            // Outcome of processing the webhook inside the dashboard.
            $table->string('status');              // received | rejected | processed | failed
            $table->text('error')->nullable();

            $table->timestamps();

            // Hot-path queries: "show me the last 20 events for domain X"
            // and "show me every webhook in the last hour".
            $table->index(['domain', 'event']);
            $table->index('created_at');
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('virtualmin_webhook_logs');
    }
};

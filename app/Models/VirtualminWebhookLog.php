<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per inbound Virtualmin webhook — accepted or rejected.
 *
 * Written by VerifyVirtualminWebhook (rejected requests, with the
 * `reason=` code in `error`) and VirtualminWebhookController
 * (accepted requests, including handler exceptions). The schema is
 * defined in 2026_04_17_000004_create_virtualmin_webhook_logs_table.
 *
 * Read paths: the Filament VirtualminWebhookLogResource exposes the
 * latest 50 rows for at-a-glance triage; operators can also `tail
 * storage/logs/laravel.log` for the corresponding Log::info /
 * Log::warning lines.
 *
 * Status values:
 *   - `received`  — accepted by middleware, passed to the controller
 *   - `processed` — controller's match() arm returned without throwing
 *   - `rejected`  — middleware bailed (see `error` for the reason code)
 *   - `failed`    — controller's match() arm threw; `error` carries the
 *                   exception message
 */
class VirtualminWebhookLog extends Model
{
    public const STATUS_RECEIVED  = 'received';
    public const STATUS_PROCESSED = 'processed';
    public const STATUS_REJECTED  = 'rejected';
    public const STATUS_FAILED    = 'failed';

    protected $fillable = [
        'event',
        'domain',
        'user',
        'home',
        'source_ip',
        'payload',
        'status',
        'error',
    ];

    protected $casts = [
        'payload' => 'array',
    ];
}

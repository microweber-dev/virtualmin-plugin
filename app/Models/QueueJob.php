<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;

/**
 * Read-only Eloquent view over Laravel's database queue (`jobs` table).
 *
 * Workers (mw-queue-worker_00 / _01 under supervisor) consume rows
 * by setting `reserved_at` and then deleting on success — so a row
 * sitting in this table either hasn't started yet or is in flight.
 * The Filament QueueJobResource surfaces this so an operator can
 * answer "is the queue draining?" without SSHing.
 *
 * The `jobs` schema doesn't have updated_at, only created_at, so we
 * disable Laravel's automatic timestamping.
 */
class QueueJob extends Model
{
    protected $table = 'jobs';

    public $timestamps = false;

    protected $casts = [
        'created_at' => 'datetime',
    ];

    /**
     * Pull the human-readable job class out of the encoded payload.
     * Database-queue payloads are JSON with a `displayName` field.
     */
    public function getDisplayNameAttribute(): string
    {
        $decoded = json_decode((string) $this->payload, true);

        return is_array($decoded) && isset($decoded['displayName'])
            ? (string) $decoded['displayName']
            : '(unknown)';
    }

    public function getReservedAtCarbonAttribute(): ?Carbon
    {
        return $this->reserved_at ? Carbon::createFromTimestamp($this->reserved_at) : null;
    }

    public function getAvailableAtCarbonAttribute(): ?Carbon
    {
        return $this->available_at ? Carbon::createFromTimestamp($this->available_at) : null;
    }

    public function getStatusAttribute(): string
    {
        if ($this->reserved_at) {
            return 'in_flight';
        }
        if ($this->available_at && $this->available_at > time()) {
            return 'delayed';
        }

        return 'pending';
    }
}

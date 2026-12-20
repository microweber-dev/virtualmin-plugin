<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;

/**
 * Public health probe — `GET /api/health`.
 *
 * Returns 200 unconditionally; the point is to prove the dashboard
 * is up (load balancer / monitoring). The path stays `/api/health`
 * so existing probes keep working.
 */
class HealthController extends ApiController
{
    public function index(): JsonResponse
    {
        return $this->ok('API is running.', [
            'service' => 'virtualmin-microweber-dashboard',
            'version' => (string) config('app.version', 'dev'),
            'time_utc' => now()->utc()->toIso8601String(),
        ]);
    }
}

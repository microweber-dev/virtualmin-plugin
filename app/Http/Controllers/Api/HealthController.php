<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;

/**
 * Public health probe — `GET /api/health`.
 *
 * Returns 200 unconditionally; the point is to prove the dashboard is
 * up and reachable (load balancer / monitoring probe). Mirrors
 * PhyrePanel's HealthController so existing monitoring that pointed
 * at PhyrePanel's /api/health still works against the Virtualmin
 * dashboard without client changes.
 */
class HealthController extends ApiController
{
    public function index(): JsonResponse
    {
        return $this->ok('API is running.', [
            'service'  => 'virtualmin-microweber-dashboard',
            'version'  => (string) config('app.version', 'dev'),
            'time_utc' => now()->utc()->toIso8601String(),
        ]);
    }
}

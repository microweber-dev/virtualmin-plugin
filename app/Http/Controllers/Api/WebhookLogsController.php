<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\VirtualminWebhookLog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only tail of the Virtualmin webhook audit log, for ops tooling
 * that wants to answer "did this domain's install event actually
 * reach us?" without SSHing to the dashboard.
 *
 *   GET /api/webhook-logs                      → paginated, newest first
 *   GET /api/webhook-logs?domain=foo.com       → filter by domain
 *   GET /api/webhook-logs?status=rejected      → filter by status
 */
class WebhookLogsController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $query = VirtualminWebhookLog::query()->orderBy('id', 'desc');

        if ($domain = trim((string) $request->query('domain', ''))) {
            $query->where('domain', $domain);
        }
        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }
        if ($event = trim((string) $request->query('event', ''))) {
            $query->where('event', $event);
        }

        $perPage = min(max((int) $request->query('per_page', 50), 1), 500);
        $rows = $query->paginate($perPage);

        return $this->ok('Webhook logs', [
            'logs'       => $rows->items(),
            'pagination' => [
                'total'        => $rows->total(),
                'per_page'     => $rows->perPage(),
                'current_page' => $rows->currentPage(),
                'last_page'    => $rows->lastPage(),
            ],
        ]);
    }
}

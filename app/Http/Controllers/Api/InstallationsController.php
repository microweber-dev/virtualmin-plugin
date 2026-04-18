<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\MicroweberInstallation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only index + show over `microweber_installations`.
 *
 *   GET /api/installations                 → paginated list, optional ?domain=foo filter
 *   GET /api/installations/{id}            → single row by id
 *
 * Replaces PhyrePanel's /api/hosting-subscriptions surface. Write
 * operations (create/delete) are intentionally NOT exposed: the
 * Virtualmin plugin is the source of truth — installs land via the
 * webhook, not through this API.
 */
class InstallationsController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $query = MicroweberInstallation::query();

        if ($domain = trim((string) $request->query('domain', ''))) {
            $query->where('domain_name', $domain);
        }
        if ($status = trim((string) $request->query('status', ''))) {
            $query->where('status', $status);
        }

        $perPage = min(max((int) $request->query('per_page', 25), 1), 200);

        $rows = $query->orderBy('id', 'desc')->paginate($perPage);

        return $this->ok('Installations found', [
            'installations' => $rows->items(),
            'pagination'    => [
                'total'        => $rows->total(),
                'per_page'     => $rows->perPage(),
                'current_page' => $rows->currentPage(),
                'last_page'    => $rows->lastPage(),
            ],
        ]);
    }

    public function show(int $id): JsonResponse
    {
        $row = MicroweberInstallation::find($id);
        if (!$row) {
            return $this->error('Installation not found', 404);
        }

        return $this->ok('Installation found', ['installation' => $row]);
    }
}

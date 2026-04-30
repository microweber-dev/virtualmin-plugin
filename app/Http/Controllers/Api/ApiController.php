<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Shared base for /api/* controllers. Same shape as PhyrePanel's
 * ApiController: every endpoint returns a uniform envelope
 * `{status, message, data?}` so CLI tooling can rely on a stable
 * JSON contract.
 */
abstract class ApiController extends Controller
{
    protected function ok(string $message, array $data = [], int $status = 200): JsonResponse
    {
        $payload = ['status' => 'ok', 'message' => $message];
        if ($data !== []) {
            $payload['data'] = $data;
        }

        return response()->json($payload, $status);
    }

    protected function error(string $message, int $status = 400, array $extra = []): JsonResponse
    {
        return response()->json(
            array_merge(['status' => 'error', 'message' => $message], $extra),
            $status,
        );
    }
}

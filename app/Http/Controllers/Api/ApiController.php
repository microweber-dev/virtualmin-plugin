<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Shared base for /api/* controllers. Every endpoint returns
 * `{status, message, data?}` so callers can rely on one JSON shape.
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

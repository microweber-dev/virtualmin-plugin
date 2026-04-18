<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\ApiKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gate for `/api/*` endpoints. Ports PhyrePanel's ApiKeyMiddleware
 * signature: caller sends `X-Api-Key` + `X-Api-Secret` headers, we
 * look up the matching ApiKey row, optionally check IP allowlist,
 * and return 401 `{"error": "Unauthorized"}` on any failure.
 *
 * Note: this middleware is explicit-per-route (bound in routes/api.php
 * under a `Route::middleware(...)` group), not global — the Virtualmin
 * webhook and the health endpoint both live at /api/* but use their
 * own auth (VerifyVirtualminWebhook for the former, public for the
 * latter).
 */
class ApiKeyMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $key    = (string) $request->header('X-Api-Key', '');
        $secret = (string) $request->header('X-Api-Secret', '');
        $ip     = $request->ip();

        $row = $key !== '' && $secret !== ''
            ? ApiKey::where('api_key', $key)->where('api_secret', $secret)->first()
            : null;

        if (!$row) {
            return response()->json(['error' => 'Unauthorized'], 401);
        }

        if ($row->enable_whitelisted_ips) {
            $allowed = array_filter(array_map('trim', explode(',', (string) $row->whitelisted_ips)));
            if (!in_array($ip, $allowed, true)) {
                return response()->json(['error' => 'Unauthorized'], 401);
            }
        }

        // Best-effort audit: record last use. Don't block the request
        // if the UPDATE fails (read replica, locked table, etc.).
        try {
            $row->forceFill(['last_used_at' => now()])->saveQuietly();
        } catch (\Throwable) {
            // swallow
        }

        return $next($request);
    }
}

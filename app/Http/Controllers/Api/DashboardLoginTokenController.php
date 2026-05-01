<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\DashboardLoginToken;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class DashboardLoginTokenController extends ApiController
{
    /**
     * Port PhyrePanel's "generate login token" flow to the current
     * operator dashboard: API-key-authenticated callers can mint a
     * short-lived, one-time login URL for an existing dashboard user.
     */
    public function store(User $user, Request $request): JsonResponse
    {
        $user->dashboardLoginTokens()->delete();

        $plainToken = Str::random(64);
        $expiresAt = now()->addMinute();

        DashboardLoginToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => $expiresAt,
            'ip_address' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
        ]);

        return $this->ok('Login token generated', [
            'token' => $plainToken,
            'login_url' => route('users.login-with-token', [
                'user' => $user->id,
                'token' => $plainToken,
            ]),
            'expires_at' => $expiresAt->toIso8601String(),
        ]);
    }
}

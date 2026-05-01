<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class DashboardLoginTokenController extends Controller
{
    /**
     * Consume a short-lived login token and establish the operator's
     * dashboard session, mirroring the old panel's token-login flow.
     */
    public function __invoke(User $user, Request $request): RedirectResponse
    {
        $plainToken = (string) $request->query('token', '');
        if ($plainToken === '') {
            return redirect()->route('filament.admin.auth.login');
        }

        $token = $user->dashboardLoginTokens()
            ->where('token_hash', hash('sha256', $plainToken))
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if ($token === null) {
            return redirect()->route('filament.admin.auth.login');
        }

        $token->forceFill(['used_at' => now()])->save();

        Auth::login($user);
        $request->session()->regenerate();

        return redirect('/admin');
    }
}

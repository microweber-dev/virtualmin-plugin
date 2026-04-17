<?php

declare(strict_types=1);

use App\Http\Controllers\VirtualminWebhookController;
use App\Http\Middleware\VerifyVirtualminWebhook;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| These routes are loaded by bootstrap/app.php with the `api` prefix and
| the `api` middleware group, so every path below is mounted under /api.
| Any public HTTP surface the dashboard exposes belongs here.
|
*/

// ----------------------------------------------------------------------------
// Virtualmin plugin webhook
// ----------------------------------------------------------------------------
//
// The Perl module posts a signed JSON body here (see
// plugin/virtualmin-microweber-lib.pl::notify_laravel_dashboard). The
// middleware enforces source IP, shared secret, HMAC signature and
// timestamp skew — anything that fails those checks never reaches the
// controller. The route name lets tests hit it via route('virtualmin.webhook').
Route::post('/virtualmin/webhook', [VirtualminWebhookController::class, 'handle'])
    ->middleware(VerifyVirtualminWebhook::class)
    ->name('virtualmin.webhook');

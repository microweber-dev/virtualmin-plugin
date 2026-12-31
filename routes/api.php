<?php

declare(strict_types=1);

use App\Http\Controllers\Api\DashboardLoginTokenController;
use App\Http\Controllers\Api\DomainsController;
use App\Http\Controllers\Api\HealthController;
use App\Http\Controllers\Api\InstallationsController;
use App\Http\Controllers\Api\MicroweberSettingsController;
use App\Http\Controllers\Api\WebhookLogsController;
use App\Http\Controllers\VirtualminWebhookController;
use App\Http\Middleware\ApiKeyMiddleware;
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

// ----------------------------------------------------------------------------
// Public health probe
// ----------------------------------------------------------------------------
//
// No auth — load balancers and monitoring probes hit this to confirm
// the dashboard is up. Monitoring that already calls /api/health
// keeps working.
Route::get('/health', [HealthController::class, 'index'])->name('api.health');

// ----------------------------------------------------------------------------
// API-key-protected resource endpoints
// ----------------------------------------------------------------------------
//
// Callers send `X-Api-Key` + `X-Api-Secret` header pair. Keys are
// managed via the `api_keys` table (one row per caller); see
// App\Models\ApiKey::generateKey / generateSecret for new keys.
Route::middleware(ApiKeyMiddleware::class)->group(function () {
    // Microweber installations — read-only reflection of the local DB.
    // Writes belong to the Virtualmin plugin, not this API.
    Route::get('/installations', [InstallationsController::class, 'index'])->name('api.installations.index');
    Route::get('/installations/{id}', [InstallationsController::class, 'show'])->whereNumber('id')->name('api.installations.show');

    // Virtualmin domains — read + write via the CLI service so external
    // tooling can provision MW sites over HTTP. POST defaults to
    // `with_microweber=true` so the plugin's `feature_setup` runs
    // install-microweber.sh + auto-fcgid + dashboard webhook in turn.
    Route::get('/domains', [DomainsController::class, 'index'])->name('api.domains.index');
    Route::post('/domains', [DomainsController::class, 'store'])->name('api.domains.store');
    Route::get('/domains/{domain}', [DomainsController::class, 'show'])->where('domain', '[A-Za-z0-9.\-]+')->name('api.domains.show');
    Route::patch('/domains/{domain}', [DomainsController::class, 'update'])->where('domain', '[A-Za-z0-9.\-]+')->name('api.domains.update');
    Route::post('/domains/{domain}/aliases', [DomainsController::class, 'addAlias'])->where('domain', '[A-Za-z0-9.\-]+')->name('api.domains.aliases.store');
    Route::post('/domains/{domain}/disable', [DomainsController::class, 'disable'])->where('domain', '[A-Za-z0-9.\-]+')->name('api.domains.disable');
    Route::post('/domains/{domain}/enable', [DomainsController::class, 'enable'])->where('domain', '[A-Za-z0-9.\-]+')->name('api.domains.enable');
    Route::delete('/domains/{domain}', [DomainsController::class, 'destroy'])->where('domain', '[A-Za-z0-9.\-]+')->name('api.domains.destroy');
    Route::post('/domains/{domain}/admin-login-token', [DomainsController::class, 'adminLoginToken'])->where('domain', '[A-Za-z0-9.\-]+')->name('api.domains.admin-login-token');
    Route::post('/domains/{domain}/apply-template', [DomainsController::class, 'applyTemplate'])->where('domain', '[A-Za-z0-9.\-]+')->name('api.domains.apply-template');

    // External systems (for example WHMCS/SaaS) can mint a one-time
    // dashboard login URL for an operator user.
    Route::match(['GET', 'POST'], '/users/{user}/generate-login-token', [DashboardLoginTokenController::class, 'store'])
        ->whereNumber('user')
        ->name('api.users.generate-login-token');

    // Webhook audit log tail — for ops tooling.
    Route::get('/webhook-logs', [WebhookLogsController::class, 'index'])->name('api.webhook-logs.index');

    // Microweber operator-facing config — same source of truth as the
    // Filament settings pages. POSTing
    // here writes the underlying Setting row (or branding_saas.json
    // for whitelabel) AND dispatches the relevant fan-out job, so an
    // external CI/CD or customer-portal can drive the cluster without
    // going through Filament.
    Route::get('/microweber/settings', [MicroweberSettingsController::class, 'showSettings'])->name('api.microweber.settings.show');
    Route::post('/microweber/settings', [MicroweberSettingsController::class, 'updateSettings'])->name('api.microweber.settings.update');
    Route::get('/microweber/whitelabel', [MicroweberSettingsController::class, 'showWhitelabel'])->name('api.microweber.whitelabel.show');
    Route::post('/microweber/whitelabel', [MicroweberSettingsController::class, 'updateWhitelabel'])->name('api.microweber.whitelabel.update');
    Route::get('/microweber/env-vars', [MicroweberSettingsController::class, 'showEnvVars'])->name('api.microweber.env-vars.show');
    Route::post('/microweber/env-vars', [MicroweberSettingsController::class, 'updateEnvVars'])->name('api.microweber.env-vars.update');
    Route::get('/microweber/whmcs-connector', [MicroweberSettingsController::class, 'showWhmcsConnector'])->name('api.microweber.whmcs-connector.show');
    Route::post('/microweber/whmcs-connector', [MicroweberSettingsController::class, 'updateWhmcsConnector'])->name('api.microweber.whmcs-connector.update');
});

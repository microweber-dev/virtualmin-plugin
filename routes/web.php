<?php

use App\Http\Controllers\DashboardLoginTokenController;
use App\Http\Controllers\SharedTreePreviewController;
use App\Models\MicroweberInstallation;
use Illuminate\Support\Facades\Route;

/**
 * Public landing — Microweber-Virtualmin-Plugin welcome page.
 *
 * Pulls live cluster state from the local DB so the public face of
 * the dashboard reflects what's actually running on this host
 * (install count, shared-MW version detected on disk, configured
 * dashboard URL). This is what justifies serving the page through
 * Blade rather than a static file: the values update on every
 * request without a build step.
 */
Route::get('/', function () {
    $sharedPath = (string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest');
    $sharedVersion = null;
    foreach (['version.txt', 'VERSION', 'src/version.txt'] as $candidate) {
        $f = rtrim($sharedPath, '/').'/'.$candidate;
        if (is_file($f)) {
            $sharedVersion = trim((string) @file_get_contents($f));
            break;
        }
    }

    // Best-effort install count. If the table doesn't exist yet
    // (fresh checkout before migrations) or the DB is offline, we
    // pass null so the view renders a "—" placeholder instead of
    // 500'ing the public landing page.
    $installCount = null;
    try {
        $installCount = MicroweberInstallation::query()
            ->where('status', MicroweberInstallation::STATUS_ACTIVE)
            ->count();
    } catch (Throwable $e) {
        // swallow — the landing page must never 500
    }

    return view('welcome', [
        'installCount' => $installCount,
        'sharedPath' => $sharedPath,
        'sharedVersion' => $sharedVersion,
        'dashboardUrl' => (string) config('virtualmin.dashboard_url', ''),
    ]);
});

Route::get('/users/{user}/login-with-token', DashboardLoginTokenController::class)
    ->whereNumber('user')
    ->name('users.login-with-token');

Route::get('/shared-preview/template/{name}', SharedTreePreviewController::class)
    ->where('name', '[A-Za-z0-9][A-Za-z0-9._-]{0,80}')
    ->name('shared-tree.preview');

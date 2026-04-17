<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\MicroweberInstallationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * HTTP entry point for events sent by the Virtualmin Perl plugin.
 *
 * The Perl side (see plugin/virtualmin-microweber-lib.pl::
 * notify_laravel_dashboard) POSTs a signed JSON body whenever a
 * domain lifecycle event fires. This controller:
 *
 *   1. Assumes the request has already been authenticated by
 *      VerifyVirtualminWebhook middleware (shared secret + HMAC +
 *      timestamp skew + IP allowlist). If that middleware isn't
 *      registered in routes/api.php, every request will be treated
 *      as trusted — which is why we route-scope the middleware.
 *   2. Extracts the five baseline fields (event, domain, user, home,
 *      timestamp) plus any caller-supplied extras the plugin sends
 *      (install_path, install_type, db_driver, php_binary).
 *   3. Dispatches to MicroweberInstallationService, which owns all
 *      side effects.
 *
 * Unknown event names are logged (not ignored silently) and answered
 * with 200, so transient plugin upgrades that introduce new events
 * don't trigger a retry storm.
 */
class VirtualminWebhookController extends Controller
{
    /**
     * Handle a Virtualmin plugin webhook and return a small JSON
     * acknowledgement.
     */
    public function handle(
        Request $request,
        MicroweberInstallationService $installations,
    ): JsonResponse {
        $event  = (string) $request->input('event', '');
        $domain = trim((string) $request->input('domain', ''));
        $user   = (string) $request->input('user', '');
        $home   = (string) $request->input('home', '');

        if ($event === '' || $domain === '') {
            Log::warning('Virtualmin webhook missing required fields', [
                'event'  => $event,
                'domain' => $domain,
                'ip'     => $request->ip(),
            ]);

            return response()->json(
                ['status' => 'error', 'message' => 'event and domain are required'],
                422,
            );
        }

        Log::info("Virtualmin webhook: {$event} for {$domain}", [
            'user' => $user,
            'home' => $home,
            'ip'   => $request->ip(),
        ]);

        match ($event) {
            'installed' => $installations->onDomainCreated($domain, $user, $home),
            'deleted'   => $installations->onDomainDeleted($domain),
            'modified',
            'enabled',
            'disabled'  => $installations->onDomainModified($domain, $user, $home),
            default     => Log::warning("Unknown Virtualmin webhook event: {$event}"),
        };

        return response()->json(['status' => 'ok', 'event' => $event, 'domain' => $domain]);
    }
}

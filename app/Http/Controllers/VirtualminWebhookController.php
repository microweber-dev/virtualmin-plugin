<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\VirtualminWebhookLog;
use App\Services\MicroweberInstallationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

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
        $payload = $request->json()->all() ?: $request->all();

        if ($event === '' || $domain === '') {
            Log::warning('Virtualmin webhook missing required fields', [
                'event'  => $event,
                'domain' => $domain,
                'ip'     => $request->ip(),
            ]);

            $this->logAudit($request, $event, $domain, $user, $home, $payload,
                VirtualminWebhookLog::STATUS_REJECTED,
                'missing_required_fields');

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

        // Mark the request as received before invoking the side-effecting
        // service call. If the handler then throws, the catch block
        // updates the same row to status=failed with the exception
        // message, so a single audit row tracks the full lifecycle.
        $log = $this->logAudit($request, $event, $domain, $user, $home, $payload,
            VirtualminWebhookLog::STATUS_RECEIVED);

        // Everything the plugin sent other than the baseline fields
        // is forwarded as extras so onDomainCreated can honour the
        // per-plan install_type / db_driver / language / template
        // / install_path / php_binary values the plugin resolved
        // (via plan_setting) rather than re-deriving them.
        $extras = array_diff_key(
            $payload,
            array_flip(['event', 'domain', 'user', 'home', 'timestamp']),
        );

        try {
            match ($event) {
                'installed' => $installations->onDomainCreated($domain, $user, $home, $extras),
                'deleted'   => $installations->onDomainDeleted($domain),
                'modified',
                'enabled',
                'disabled'  => $installations->onDomainModified($domain, $user, $home),
                default     => Log::warning("Unknown Virtualmin webhook event: {$event}"),
            };

            $log?->update(['status' => VirtualminWebhookLog::STATUS_PROCESSED]);
        } catch (Throwable $e) {
            Log::error("Virtualmin webhook handler failed for {$event}/{$domain}: " . $e->getMessage());
            $log?->update([
                'status' => VirtualminWebhookLog::STATUS_FAILED,
                'error'  => $e->getMessage(),
            ]);
            // Don't 500 — the plugin's retry would just re-create the
            // same failure. Surface "ok" with a warning so the webhook
            // sender doesn't queue retries against a permanent fault.
        }

        return response()->json(['status' => 'ok', 'event' => $event, 'domain' => $domain]);
    }

    /**
     * Persist one audit row (best-effort — never lets a logging
     * failure mask the real handler outcome).
     *
     * @param array<string, mixed> $payload
     */
    protected function logAudit(
        Request $request,
        string $event,
        string $domain,
        string $user,
        string $home,
        array $payload,
        string $status,
        ?string $error = null,
    ): ?VirtualminWebhookLog {
        try {
            return VirtualminWebhookLog::create([
                'event'     => $event,
                'domain'    => $domain,
                'user'      => $user !== '' ? $user : null,
                'home'      => $home !== '' ? $home : null,
                'source_ip' => $request->ip(),
                'payload'   => $payload,
                'status'    => $status,
                'error'     => $error,
            ]);
        } catch (Throwable $e) {
            Log::warning('Failed to persist webhook to audit log: ' . $e->getMessage());
            return null;
        }
    }
}

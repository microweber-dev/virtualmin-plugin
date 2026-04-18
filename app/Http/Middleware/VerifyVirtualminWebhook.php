<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\VirtualminWebhookLog;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Verifies webhook posts from the Virtualmin Perl plugin before they
 * reach VirtualminWebhookController.
 *
 * Every layer here matches what plugin/virtualmin-microweber-lib.pl::
 * notify_laravel_dashboard sends:
 *
 *   1. Source IP allowlist — by default only 127.0.0.1 and ::1, since
 *      the plugin and the dashboard live on the same Virtualmin host.
 *      Override with VIRTUALMIN_WEBHOOK_ALLOWED_IPS when you genuinely
 *      split them across machines.
 *
 *   2. Shared-secret key — the X-Webhook-Key header must match the
 *      configured secret byte-for-byte. Kept for backwards compatibility
 *      with older plugin builds that don't yet sign payloads.
 *
 *   3. HMAC-SHA256 signature — the X-Webhook-Signature header carries
 *      `sha256=<hex>` over "<X-Webhook-Timestamp>.<raw-body>" so the
 *      body is tamper-evident end-to-end.
 *
 *   4. Timestamp skew — replay protection. Reject anything whose
 *      timestamp is more than VIRTUALMIN_WEBHOOK_MAX_SKEW seconds off
 *      from wall-clock time (default 300).
 *
 * Every rejection path logs a concise reason at WARNING level without
 * echoing the signature or key, so the laravel log is safe to share.
 */
class VerifyVirtualminWebhook
{
    public function handle(Request $request, Closure $next): Response
    {
        // 1. IP allowlist
        $allowed = (array) config('virtualmin.webhook_allowed_ips', []);
        $ip      = $request->ip();
        if ($allowed !== [] && $ip !== null && !in_array($ip, $allowed, true)) {
            return $this->reject($request, 'ip_not_allowed', ['ip' => $ip]);
        }

        $secret = (string) config('virtualmin.webhook_key', '');

        // If no secret is configured the dashboard has no way to verify
        // the sender. Refuse loudly rather than silently accepting — an
        // unconfigured deployment should not be writable over the wire.
        if ($secret === '') {
            return $this->reject($request, 'webhook_key_not_configured');
        }

        // 2. Shared-secret header (kept for compatibility with older
        //    plugin builds before the HMAC header shipped).
        $providedKey = (string) $request->header('X-Webhook-Key', '');
        if ($providedKey !== '' && !hash_equals($secret, $providedKey)) {
            return $this->reject($request, 'webhook_key_mismatch');
        }

        // 3. Timestamp skew
        $timestamp = (string) $request->header('X-Webhook-Timestamp', '');
        if ($timestamp === '' || !ctype_digit($timestamp)) {
            return $this->reject($request, 'timestamp_missing_or_invalid');
        }

        $maxSkew = (int) config('virtualmin.webhook_max_skew', 300);
        $skew    = abs(time() - (int) $timestamp);
        if ($skew > $maxSkew) {
            return $this->reject($request, 'timestamp_skew_exceeded', [
                'skew'     => $skew,
                'max_skew' => $maxSkew,
            ]);
        }

        // 4. HMAC-SHA256 signature of "<timestamp>.<raw-body>".
        $signatureHeader = (string) $request->header('X-Webhook-Signature', '');
        if ($signatureHeader === '') {
            return $this->reject($request, 'signature_missing');
        }

        if (!str_starts_with($signatureHeader, 'sha256=')) {
            return $this->reject($request, 'signature_algorithm_unsupported');
        }

        $provided = substr($signatureHeader, strlen('sha256='));
        $expected = hash_hmac('sha256', $timestamp . '.' . $request->getContent(), $secret);

        if (!hash_equals($expected, $provided)) {
            return $this->reject($request, 'signature_mismatch');
        }

        return $next($request);
    }

    /**
     * @param array<string, mixed> $extra
     */
    protected function reject(Request $request, string $reason, array $extra = []): JsonResponse
    {
        Log::warning("Virtualmin webhook rejected: {$reason}", array_merge([
            'ip'    => $request->ip(),
            'path'  => $request->path(),
            'event' => $request->input('event'),
        ], $extra));

        // Persist the rejection to virtualmin_webhook_logs for the
        // Filament audit page. The body may not be valid JSON
        // (signature_mismatch can fire on tampered payloads); fall
        // back to the raw input bag.
        try {
            $payload = $request->json()->all() ?: $request->all();
            VirtualminWebhookLog::create([
                'event'     => (string) ($request->input('event') ?? ''),
                'domain'    => (string) ($request->input('domain') ?? ''),
                'user'      => $request->input('user'),
                'home'      => $request->input('home'),
                'source_ip' => $request->ip(),
                'payload'   => $payload,
                'status'    => VirtualminWebhookLog::STATUS_REJECTED,
                'error'     => $reason,
            ]);
        } catch (Throwable $e) {
            // Audit logging is best-effort — never let it mask the real
            // rejection. The Log::warning above is the source of truth.
            Log::warning('Failed to persist webhook rejection to audit log: ' . $e->getMessage());
        }

        return response()->json(
            ['status' => 'error', 'reason' => $reason],
            401,
        );
    }
}

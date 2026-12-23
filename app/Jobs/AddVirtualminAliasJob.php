<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\VirtualminCliService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs `virtualmin create-domain --alias <parent>` from the queue worker
 * (php-cli) to connect a customer's CUSTOM domain to an existing site.
 *
 * Same reason as {@see CreateVirtualminDomainJob}: create-domain triggers a
 * system-wide php-fpm restart mid-flight that would 502 an in-flight HTTP
 * request, so the work must run off the request-serving process.
 *
 * After the alias exists we best-effort request a per-host Let's Encrypt
 * certificate for the custom domain (the shared *.sites.microweber.page
 * wildcard does NOT cover a customer domain). That HTTP-01 issuance only
 * succeeds once the customer's A record resolves to this host, so a failure
 * here is expected and non-fatal — the alias still routes over HTTP and the
 * customer (or an operator) can retry issuance once DNS has propagated.
 */
class AddVirtualminAliasJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public string $alias,
        public string $parent,
    ) {}

    public function handle(VirtualminCliService $virtualmin): void
    {
        Log::info("AddVirtualminAliasJob: create alias {$this->alias} -> parent {$this->parent}");

        try {
            $result = $virtualmin->createAliasDomain($this->alias, $this->parent);
        } catch (Throwable $e) {
            Log::error("AddVirtualminAliasJob: virtualmin CLI threw for {$this->alias}: ".$e->getMessage());
            throw $e;
        }

        $status = (string) ($result['status'] ?? 'error');
        if ($status !== 'success') {
            $msg = trim((string) ($result['error'] ?? '')) ?: trim((string) ($result['output'] ?? '')) ?: 'unknown';
            Log::error("AddVirtualminAliasJob: alias create failed for {$this->alias}: {$msg}", [
                'exit_code' => $result['exit_code'] ?? null,
            ]);
            throw new \RuntimeException("alias create failed: {$msg}");
        }

        Log::info("AddVirtualminAliasJob: alias {$this->alias} created");

        // Best-effort HTTPS for the custom domain. Will fail until the
        // customer's DNS points here — log + continue, never fail the alias.
        try {
            $le = $virtualmin->requestLetsEncrypt($this->alias);
            $leStatus = (string) ($le['status'] ?? 'error');
            if ($leStatus === 'success') {
                Log::info("AddVirtualminAliasJob: Let's Encrypt issued for {$this->alias}");
            } else {
                $leMsg = trim((string) ($le['error'] ?? '')) ?: trim((string) ($le['output'] ?? '')) ?: 'unknown';
                Log::warning("AddVirtualminAliasJob: LE issuance deferred for {$this->alias} (DNS not ready?): {$leMsg}");
            }
        } catch (Throwable $e) {
            Log::warning("AddVirtualminAliasJob: LE issuance threw for {$this->alias}: ".$e->getMessage());
        }
    }
}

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
 * Runs `virtualmin delete-domain` from the queue worker (php-cli).
 *
 * Same reason as CreateVirtualminDomainJob: `virtualmin delete-domain`
 * triggers a system-wide `systemctl restart php8.4-fpm` to remove
 * the now-gone domain's pool, which kills the in-flight HTTP request
 * if we run sync. The Filament Delete action dispatches this job and
 * notifies the operator that the delete was queued.
 *
 * Cleans up the per-call override scratch file too — same as the
 * sync `DomainsController::destroy` path.
 */
class DeleteVirtualminDomainJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public string $domain,
    ) {}

    public function handle(VirtualminCliService $virtualmin): void
    {
        Log::info("DeleteVirtualminDomainJob: starting delete-domain for {$this->domain}");

        try {
            $result = $virtualmin->deleteDomain($this->domain);
        } catch (Throwable $e) {
            Log::error("DeleteVirtualminDomainJob: virtualmin CLI threw for {$this->domain}: ".$e->getMessage());
            throw $e;
        }

        $status = (string) ($result['status'] ?? 'error');
        if ($status !== 'success') {
            $msg = (string) ($result['error'] ?? $result['output'] ?? 'unknown');
            Log::error("DeleteVirtualminDomainJob: delete-domain failed for {$this->domain}: {$msg}");
            throw new \RuntimeException("delete-domain failed: {$msg}");
        }

        // Mirror the sync API DELETE path's cleanup so a re-create of the
        // same name doesn't pick up stale per-call overrides.
        $safe = preg_replace('/[^a-z0-9.\-]/i', '', $this->domain);
        $path = (string) config('virtualmin.api_override_dir', '/tmp/mw-virtualmin-overrides').'/'.$safe.'.txt';
        if (is_file($path)) {
            @unlink($path);
        }

        Log::info("DeleteVirtualminDomainJob: delete-domain succeeded for {$this->domain}");
    }
}

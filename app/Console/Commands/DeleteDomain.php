<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\DeleteVirtualminDomainJob;
use App\Services\VirtualminCliService;
use Illuminate\Console\Command;

/**
 * CLI surface over `DeleteVirtualminDomainJob` — the same path the
 * `DELETE /api/domains/{d}` controller and the Filament Delete
 * row-action both dispatch.
 *
 * Same FPM-restart-safety rationale as `microweber:create-domain`:
 * `virtualmin delete-domain` triggers a system-wide php-fpm
 * restart to remove the domain's pool. Running through the queue
 * worker (default) avoids the 502 race.
 *
 * Includes a confirmation gate by default — pass `--force` to
 * skip it for scripted use.
 */
class DeleteDomain extends Command
{
    protected $signature = 'microweber:delete-domain
                            {domain    : The fully-qualified domain name to delete}
                            {--force   : Skip the confirmation prompt (use in scripts)}
                            {--queue=true : Dispatch to the queue (default). Set false to run inline.}';

    protected $description = 'Delete a Virtualmin domain via DeleteVirtualminDomainJob (queue-by-default)';

    public function handle(): int
    {
        $domain = (string) $this->argument('domain');
        $force = (bool) $this->option('force');
        $queue = filter_var($this->option('queue'), FILTER_VALIDATE_BOOLEAN);

        if (! $force && ! $this->confirm("Delete {$domain}? This removes the Virtualmin server, its /home dir, and the dashboard row.")) {
            $this->info('Aborted.');

            return self::SUCCESS;
        }

        if ($queue) {
            DeleteVirtualminDomainJob::dispatch($domain);
            $this->info("Dispatched DeleteVirtualminDomainJob for {$domain} to the queue.");
            $this->line('  The dashboard row will disappear once the deleted webhook fires (~30-60s).');

            return self::SUCCESS;
        }

        $this->warn('Running inline — same fpm-restart caveat as microweber:create-domain.');
        (new DeleteVirtualminDomainJob($domain))
            ->handle(app(VirtualminCliService::class));
        $this->info("Done. {$domain} deleted.");

        return self::SUCCESS;
    }
}

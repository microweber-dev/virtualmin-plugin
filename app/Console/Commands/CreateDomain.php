<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\CreateVirtualminDomainJob;
use App\Services\VirtualminCliService;
use Illuminate\Console\Command;

/**
 * CLI surface over `CreateVirtualminDomainJob` — the same path the
 * `POST /api/domains` controller dispatches.
 *
 * Why a CLI for this exists: an operator scripting fleet
 * provisioning (CI, cron, customer-portal hook) wants the same
 * FPM-restart-safe queue path the API uses, without composing an
 * HTTP request + remembering API-key + secret. Calling
 * `virtualmin create-domain` directly would 502 the in-flight
 * request because of the system-wide php-fpm restart that
 * Virtualmin triggers; this command goes through the job (queued
 * by default) so the create runs in a worker that's untouched
 * by the FPM restart.
 *
 * Inline mode (--queue=false) is supported but discouraged for
 * anything other than scripted dev provisioning — the FPM-restart
 * race that motivated the job in the first place applies to any
 * synchronous caller.
 */
class CreateDomain extends Command
{
    protected $signature = 'microweber:create-domain
                            {domain    : The fully-qualified domain name to create (e.g. site.example.com)}
                            {--password= : Initial Unix password for the new domain user. Required.}
                            {--description= : Human-readable description (Virtualmin --desc field)}
                            {--queue=true : Dispatch to the queue (default). Set false to run inline.}';

    protected $description = 'Create a Virtualmin domain via CreateVirtualminDomainJob (queue-by-default)';

    public function handle(): int
    {
        $domain = (string) $this->argument('domain');
        $password = (string) ($this->option('password') ?? '');
        $description = (string) ($this->option('description') ?? '');
        $queue = filter_var($this->option('queue'), FILTER_VALIDATE_BOOLEAN);

        if ($password === '') {
            $this->error('--password is required.');

            return self::FAILURE;
        }

        $extra = [];
        if ($description !== '') {
            $extra['desc'] = $description;
        }

        if ($queue) {
            CreateVirtualminDomainJob::dispatch($domain, $password, $extra);
            $this->info("Dispatched CreateVirtualminDomainJob for {$domain} to the queue.");
            $this->line('  Watch progress under Microweber → Queue Jobs in the dashboard, or via:');
            $this->line('  tail -f storage/logs/laravel.log | grep CreateVirtualminDomainJob');

            return self::SUCCESS;
        }

        $this->warn('Running inline — this will block until virtualmin create-domain finishes.');
        $this->warn('A system-wide php-fpm restart happens mid-flight; if this command was');
        $this->warn('itself invoked through fpm (uncommon), it would 502. CLI-from-shell is safe.');
        (new CreateVirtualminDomainJob($domain, $password, $extra))
            ->handle(app(VirtualminCliService::class));
        $this->info("Done. {$domain} created.");

        return self::SUCCESS;
    }
}

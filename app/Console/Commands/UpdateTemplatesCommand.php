<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\UpdateTemplates;
use Illuminate\Console\Command;

/**
 * CLI for the "Update templates" dashboard action: install/update every
 * per-template repo (github.com/<org>/<Name>-v3) into the shared tree.
 * The template set lives in config('virtualmin.templates').
 */
class UpdateTemplatesCommand extends Command
{
    protected $signature = 'microweber:update-templates
                            {--only=* : Restrict to these template names (default: the whole configured list)}
                            {--queue=true : Dispatch to the queue instead of running inline}';

    protected $description = 'Install/update the per-template repos (config virtualmin.templates) into the shared tree';

    public function handle(): int
    {
        $only = array_values(array_filter((array) $this->option('only')));
        $queue = filter_var($this->option('queue'), FILTER_VALIDATE_BOOLEAN);

        if ($queue) {
            UpdateTemplates::dispatch($only);
            $this->info('microweber:update-templates dispatched to queue'.($only ? ' ('.implode(', ', $only).')' : ''));

            return self::SUCCESS;
        }

        $this->info('Updating templates inline (this may take several minutes)…');
        (new UpdateTemplates($only))->handle();
        $this->info('microweber:update-templates finished');

        return self::SUCCESS;
    }
}

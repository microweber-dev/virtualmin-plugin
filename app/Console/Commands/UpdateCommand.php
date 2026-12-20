<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Jobs\UpdateAll;
use Illuminate\Console\Command;

/**
 * `microweber:update` — the single "update everything" entrypoint.
 *
 * Updates AND builds every template plus the core git branch (default
 * filament-5) in the shared tree, then fans the result into every
 * existing install. It is a thin front for App\Jobs\UpdateAll, which
 * chains UpdateTemplates (refresh template sources) → DownloadMicroweber
 * branch mode (pull core + composer + npm build + template:publish +
 * reinstall) in that order so one build covers both.
 *
 * Mirrors the --queue convention of microweber:download /
 * microweber:update-templates: queued by default (the build is long), run
 * inline with --queue=false to watch progress.
 */
class UpdateCommand extends Command
{
    protected $signature = 'microweber:update
                            {--only=* : Restrict the template refresh to these names (default: the whole configured list)}
                            {--branch= : Core git branch to build (default: config mw_release_branch, else filament-5)}
                            {--repo= : Git remote to pull the core from (defaults to config virtualmin.mw_git_repo)}
                            {--no-core : Skip the core branch pull + build (templates only)}
                            {--no-templates : Skip the per-template repo refresh (core only)}
                            {--queue=true : Dispatch to the queue instead of running inline}';

    protected $description = 'Update + build all templates and the core branch, then reinstall every site';

    public function handle(): int
    {
        $only = array_values(array_filter((array) $this->option('only')));
        $core = ! (bool) $this->option('no-core');
        $templates = ! (bool) $this->option('no-templates');
        $branch = (string) ($this->option('branch') ?? '') ?: null;
        $repo = (string) ($this->option('repo') ?? '') ?: null;
        $queue = filter_var($this->option('queue'), FILTER_VALIDATE_BOOLEAN);

        if (! $core && ! $templates) {
            $this->error('Nothing to do: --no-core and --no-templates were both given.');

            return self::FAILURE;
        }

        if ($queue) {
            UpdateAll::dispatch($only, $core, $templates, $branch, $repo);
            $this->info('microweber:update dispatched to queue'
                .($only ? ' (templates: '.implode(', ', $only).')' : '')
                .($core ? '' : ' [core skipped]')
                .($templates ? '' : ' [templates skipped]'));

            return self::SUCCESS;
        }

        $this->info('Running microweber:update inline (pull + composer + npm build can take several minutes)…');
        (new UpdateAll($only, $core, $templates, $branch, $repo))->handle();
        $this->info('microweber:update finished');

        return self::SUCCESS;
    }
}

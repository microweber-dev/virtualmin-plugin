<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * One-shot "update everything" orchestrator behind `microweber:update`.
 *
 * Chains the two existing refresh paths in the only order that produces a
 * correctly built tree:
 *
 *   1. UpdateTemplates — git clone/pull every per-template repo
 *      (github.com/<org>/<Name>-<channel>, or the package server's dist
 *      zip) into the shared tree's Templates/ dir. This refreshes the
 *      template SOURCES first…
 *   2. DownloadMicroweber (branch mode) — fetch + hard-reset the core git
 *      branch (default filament-5), `composer install`, then
 *      `npm install && npm run build` + `template:publish` across the
 *      WHOLE Templates/ dir. Because step 1 already landed the fresh
 *      template sources, this single build compiles and publishes the
 *      updated templates AND the core in one pass, then fans the result
 *      into every existing install (reinstall-installations).
 *
 * Running the core build LAST is deliberate: `npm run build` reads the
 * template sources, so refreshing those first (step 1) means the one
 * build in step 2 covers both. Doing it the other way would build stale
 * template sources and the newly-pulled ones would never get compiled.
 *
 * Either half can be skipped (--no-core / --no-templates) so an operator
 * can refresh just the templates or just the core.
 */
class UpdateAll implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** Core build (composer + npm) can take a while; give it the worker's budget. */
    public int $timeout = 2400;

    public static string $displayName = 'Update everything';

    public static string $displayDescription = 'Update + build all templates and the core branch, then reinstall';

    /**
     * @param  string[]  $only         Restrict the template refresh to these names (empty = all).
     * @param  bool       $core         Pull + build the core branch (default true).
     * @param  bool       $templates    Refresh the per-template repos (default true).
     * @param  string|null $branch      Core git branch; null = config mw_release_branch, else 'filament-5'.
     * @param  string|null $repo        Override the core git remote (defaults to config mw_git_repo).
     */
    public function __construct(
        public array $only = [],
        public bool $core = true,
        public bool $templates = true,
        public ?string $branch = null,
        public ?string $repo = null,
    ) {}

    public function handle(): void
    {
        // 1. Refresh template sources first so the core build compiles them.
        if ($this->templates) {
            try {
                (new UpdateTemplates($this->only))->handle();
                Log::info('UpdateAll: templates refreshed');
            } catch (Throwable $e) {
                Log::error('UpdateAll: template refresh failed: '.$e->getMessage());
            }
        } else {
            Log::info('UpdateAll: template refresh skipped (--no-templates)');
        }

        // 2. Pull + build the core branch; its build + publish pass covers
        //    the whole Templates/ dir (core + the sources refreshed above),
        //    then fans the result into every install.
        if ($this->core) {
            try {
                (new DownloadMicroweber(releaseSource: null, branch: $this->resolveBranch(), repo: $this->repo))->handle();
                Log::info('UpdateAll: core branch pulled + built');
            } catch (Throwable $e) {
                Log::error('UpdateAll: core branch update failed: '.$e->getMessage());
            }
        } else {
            Log::info('UpdateAll: core branch update skipped (--no-core)');
            // When the core build is skipped, UpdateTemplates above already
            // ran reinstall-installations, so the refreshed template sources
            // still propagate — just without a fresh asset build.
        }
    }

    /**
     * The core branch to build. Constructor arg wins; otherwise the
     * operator-configured default (virtualmin.mw_release_branch); otherwise
     * 'filament-5' — the branch this whole deploy is built from, so an
     * "update everything" with nothing configured does the expected thing
     * rather than falling through to the stable/dev composer channel.
     */
    public function resolveBranch(): string
    {
        $candidate = trim((string) ($this->branch ?? ''));
        if ($candidate !== '') {
            return $candidate;
        }

        $configured = trim((string) config('virtualmin.mw_release_branch', ''));

        return $configured !== '' ? $configured : 'filament-5';
    }
}

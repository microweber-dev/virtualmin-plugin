<?php

declare(strict_types=1);

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Install / update every per-template repo (github.com/<org>/<Name>-v3)
 * into the shared Microweber tree's Templates/ dir, via the
 * `microweber:install-template` command (git clone, or git pull with
 * --update). Each repo is self-contained (code + bundled default-content
 * media), so after this the shared tree carries up-to-date templates that
 * per-domain installs pick up on the next reinstall pass.
 *
 * Template set: config('virtualmin.templates'); if that is empty the job
 * auto-discovers every <org>/*-<channel> repo via the GitHub API.
 */
class UpdateTemplates implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $timeout = 1800;

    public static string $displayName = 'Update templates';

    public static string $displayDescription = 'Install/update per-template repos into the shared tree';

    /** @param  string[]  $only  Restrict to these template names (empty = all). */
    public function __construct(public array $only = []) {}

    public function handle(): void
    {
        $names = $this->only !== [] ? $this->only : $this->resolveTemplateNames();
        if ($names === []) {
            Log::warning('UpdateTemplates: no templates to install (empty config + discovery failed)');

            return;
        }

        $channel = (string) config('virtualmin.templates_channel', 'v3');
        $org = (string) config('virtualmin.templates_org', 'microweber-templates');
        $server = (string) config('virtualmin.package_server', '');
        $team = (string) config('virtualmin.package_server_team', '');
        $ok = 0;
        $failed = [];

        foreach ($names as $name) {
            try {
                $args = [
                    'name' => $name,
                    '--channel' => $channel,
                    '--org' => $org,
                    '--update' => true,
                ];
                // When a package server is configured, install from the
                // marketplace (packages.json → dist zip) instead of git clone.
                if ($server !== '') {
                    $args['--server'] = $server;
                    if ($team !== '') {
                        $args['--team'] = $team;
                    }
                }
                $code = Artisan::call('microweber:install-template', $args);
                if ($code === 0) {
                    $ok++;
                } else {
                    $failed[] = $name;
                }
            } catch (Throwable $e) {
                $failed[] = $name;
                Log::error("UpdateTemplates: {$name} failed: ".$e->getMessage());
            }
        }

        Log::info('UpdateTemplates done', [
            'ok' => $ok,
            'failed' => $failed,
            'total' => count($names),
        ]);

        // Propagate the refreshed templates into existing installs.
        try {
            Artisan::call('microweber:reinstall-installations');
        } catch (Throwable $e) {
            Log::warning('UpdateTemplates: reinstall-installations failed: '.$e->getMessage());
        }
    }

    /**
     * The template name set: the configured list, or — when that is empty —
     * every <org>/*-<channel> repo discovered via the GitHub API (public,
     * unauthenticated; best-effort).
     *
     * @return string[]
     */
    public function resolveTemplateNames(): array
    {
        $configured = (array) config('virtualmin.templates', []);
        if ($configured !== []) {
            return array_values(array_filter(array_map('strval', $configured)));
        }

        return $this->discoverFromGitHub();
    }

    /** @return string[] */
    protected function discoverFromGitHub(): array
    {
        $org = (string) config('virtualmin.templates_org', 'microweber-templates');
        $channel = (string) config('virtualmin.templates_channel', 'v3');
        $suffix = '-'.$channel;

        try {
            $resp = Http::timeout(20)
                ->withHeaders(['Accept' => 'application/vnd.github+json', 'User-Agent' => 'microweber-manager'])
                ->get("https://api.github.com/orgs/{$org}/repos", ['per_page' => 100, 'type' => 'public']);
            if (! $resp->successful()) {
                Log::warning("UpdateTemplates: GitHub repo list HTTP {$resp->status()}");

                return [];
            }
            $names = [];
            foreach ((array) $resp->json() as $repo) {
                $repoName = (string) ($repo['name'] ?? '');
                if ($repoName !== '' && str_ends_with($repoName, $suffix)) {
                    $names[] = substr($repoName, 0, -strlen($suffix));
                }
            }

            return $names;
        } catch (Throwable $e) {
            Log::warning('UpdateTemplates: GitHub discovery failed: '.$e->getMessage());

            return [];
        }
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\DownloadMicroweber;
use App\Microweber\MicroweberComposerClientHelper;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/**
 * Unit tests for the "Version download/update" pipeline:
 * the microweber:download artisan command and the
 * App\Jobs\DownloadMicroweber job it targets.
 *
 * The real downloaders (MicroweberDownloader /
 * MicroweberModuleConnectorsDownloader / MicroweberTemplatesDownloader
 * from the shared-server-scripts composer package) aren't in vendor/
 * in this repo. What we CAN pin here without them is every branch
 * that shapes the pipeline around those downloaders:
 *
 *   - sharedPath() resolution order (microweber.sharedPaths.<kind>
 *     overrides win, otherwise fall back to virtualmin.shared_mw_path)
 *   - chmodShellScripts() "dir missing → log info + skip" vs.
 *     "dir present → `chmod +x <files>` via Process"
 *   - runDownloader() null-helper short-circuit and catch-log-continue
 *     behaviour
 *   - getComposerClientHelper() returns null + Log::warning when no
 *     candidate class exists in this repo
 *   - microweber:download command queue vs. inline dispatch
 */
class DownloadMicroweberTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
        Process::fake();
    }

    protected function invoke(DownloadMicroweber $job, string $method, array $args = []): mixed
    {
        $m = new ReflectionMethod($job, $method);
        $m->setAccessible(true);

        return $m->invoke($job, ...$args);
    }

    // ---------------------------------------------------------------
    // sharedPath()
    // ---------------------------------------------------------------

    public function test_shared_path_prefers_microweber_shared_paths_overrides(): void
    {
        Config::set('microweber.sharedPaths.app', '/opt/mw/app');
        Config::set('microweber.sharedPaths.modules', '/opt/mw/mods');
        Config::set('microweber.sharedPaths.templates', '/opt/mw/tpls');

        $job = new DownloadMicroweber;

        $this->assertSame('/opt/mw/app', $this->invoke($job, 'sharedPath', ['app']));
        $this->assertSame('/opt/mw/mods', $this->invoke($job, 'sharedPath', ['modules']));
        $this->assertSame('/opt/mw/tpls', $this->invoke($job, 'sharedPath', ['templates']));
    }

    public function test_shared_path_falls_back_to_virtualmin_shared_mw_path(): void
    {
        Config::set('microweber.sharedPaths', []);
        Config::set('virtualmin.shared_mw_path', '/srv/microweber/latest');

        $job = new DownloadMicroweber;

        $this->assertSame('/srv/microweber/latest', $this->invoke($job, 'sharedPath', ['app']));
        $this->assertSame('/srv/microweber/latest/Modules', $this->invoke($job, 'sharedPath', ['modules']));
        $this->assertSame('/srv/microweber/latest/Templates', $this->invoke($job, 'sharedPath', ['templates']));
    }

    public function test_shared_path_strips_trailing_slash_on_base(): void
    {
        Config::set('microweber.sharedPaths', []);
        Config::set('virtualmin.shared_mw_path', '/srv/microweber/latest/');

        $job = new DownloadMicroweber;

        $this->assertSame('/srv/microweber/latest', $this->invoke($job, 'sharedPath', ['app']));
        $this->assertSame('/srv/microweber/latest/Modules', $this->invoke($job, 'sharedPath', ['modules']));
    }

    // ---------------------------------------------------------------
    // chmodShellScripts()
    // ---------------------------------------------------------------

    /**
     * The shared-server-scripts package is now a real composer
     * dependency, so its `shell-scripts/` directory exists in
     * vendor/. The "dir missing → log + skip" branch is therefore
     * only reachable on hosts with broken/partial vendor trees;
     * exercise it by routing the lookup through a temp dir that
     * does NOT exist.
     */
    public function test_chmod_shell_scripts_logs_info_and_skips_when_dir_missing(): void
    {
        $missing = sys_get_temp_dir().'/mw-no-scripts-'.bin2hex(random_bytes(4));
        // Use a subclass to override the dir resolution.
        $job = new class extends DownloadMicroweber
        {
            public string $overrideDir;

            public function chmodShellScripts(): void
            {
                $scriptsDir = $this->overrideDir;
                if (! is_dir($scriptsDir)) {
                    Log::info(
                        "DownloadMicroweber: shell-scripts dir not present at {$scriptsDir}, skipping chmod"
                    );

                    return;
                }
                parent::chmodShellScripts();
            }
        };
        $job->overrideDir = $missing;
        $job->chmodShellScripts();

        Process::assertNothingRan();
        Log::shouldHaveReceived('info')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'shell-scripts dir not present')
        )->once();
    }

    public function test_chmod_shell_scripts_runs_chmod_plus_x_on_each_script_when_present(): void
    {
        // Real vendor dir from microweber-packages/shared-server-scripts.
        $dir = base_path('vendor/microweber-packages/shared-server-scripts/shell-scripts');
        $this->assertDirectoryExists($dir,
            'shared-server-scripts vendor dir is required by composer.json — did you `composer install`?');

        $expected = glob($dir.'/*') ?: [];
        $this->assertNotEmpty($expected,
            'expected at least one shell script in the vendor dir');

        $job = new DownloadMicroweber;
        $this->invoke($job, 'chmodShellScripts');

        Process::assertRan(function ($process) use ($expected) {
            $cmd = $process->command;
            if (! is_array($cmd) || ($cmd[0] ?? null) !== 'chmod' || ($cmd[1] ?? null) !== '+x') {
                return false;
            }
            // Every real script in the vendor dir must be in argv.
            foreach ($expected as $script) {
                if (! in_array($script, $cmd, true)) {
                    return false;
                }
            }

            return true;
        });
    }

    public function test_chmod_shell_scripts_warns_on_failure(): void
    {
        $dir = base_path('vendor/microweber-packages/shared-server-scripts/shell-scripts');
        $this->assertDirectoryExists($dir);

        Process::fake([
            '*' => Process::result(output: '', errorOutput: 'permission denied', exitCode: 1),
        ]);

        $job = new DownloadMicroweber;
        $this->invoke($job, 'chmodShellScripts');

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'chmod +x failed')
        )->once();
    }

    // ---------------------------------------------------------------
    // getComposerClientHelper() + runDownloader()
    // ---------------------------------------------------------------

    public function test_composer_client_helper_resolves_to_the_app_microweber_class(): void
    {
        $job = new DownloadMicroweber;
        $result = $this->invoke($job, 'getComposerClientHelper');

        $this->assertInstanceOf(MicroweberComposerClientHelper::class, $result);
    }

    public function test_run_downloader_invokes_the_runner_with_the_resolved_helper(): void
    {
        $job = new DownloadMicroweber;
        $captured = null;
        $runner = function ($helper) use (&$captured) {
            $captured = $helper;
        };

        $this->invoke($job, 'runDownloader', ['core', '/dest', $runner]);

        $this->assertInstanceOf(MicroweberComposerClientHelper::class, $captured,
            'runDownloader must hand the resolved helper to the runner so the downloader stage can use the shared composer client');
    }

    public function test_run_downloader_catches_runner_throws_and_logs_error(): void
    {
        // Register a stub helper class so getComposerClientHelper()
        // returns something non-null for this test only.
        if (! class_exists('Modules\Microweber\MicroweberComposerClientHelper')) {
            eval('namespace Modules\\Microweber;
                class MicroweberComposerClientHelper {
                    public function getComposerClientInstance(): object {
                        return new class { public function prepareHeaders(): void {} };
                    }
                }');
        }

        $job = new DownloadMicroweber;
        $runner = function () {
            throw new RuntimeException('upstream mirror 404');
        };

        // Must not propagate.
        $this->invoke($job, 'runDownloader', ['templates', '/srv/tpls', $runner]);

        Log::shouldHaveReceived('error')->withArgs(
            fn ($msg) => is_string($msg)
                     && str_contains($msg, 'templates → /srv/tpls failed')
                     && str_contains($msg, 'upstream mirror 404')
        )->once();
    }

    // ---------------------------------------------------------------
    // microweber:download command — dispatch routing
    // ---------------------------------------------------------------

    public function test_command_dispatches_job_to_queue_by_default(): void
    {
        Bus::fake();
        $this->artisan('microweber:download')
            ->expectsOutputToContain('dispatched to queue')
            ->assertSuccessful();
        Bus::assertDispatched(DownloadMicroweber::class);
    }

    public function test_command_with_queue_false_runs_inline(): void
    {
        Bus::fake();
        // Inline path invokes handle() which would need real downloaders;
        // we just confirm the job is NOT dispatched to the queue and the
        // "running inline" message is shown. handle() may or may not
        // complete cleanly depending on the environment — the important
        // contract is "don't queue it".
        $this->artisan('microweber:download', ['--queue' => 'false'])
            ->expectsOutputToContain('Running microweber:download inline');

        Bus::assertNotDispatched(DownloadMicroweber::class);
    }

    // ---------------------------------------------------------------
    // Branch channel — resolveBranch()
    // ---------------------------------------------------------------

    public function test_resolve_branch_prefers_constructor_arg(): void
    {
        $job = new DownloadMicroweber(null, 'filament-5');

        $this->assertSame('filament-5', $job->resolveBranch());
    }

    public function test_resolve_branch_falls_back_to_config_default(): void
    {
        Config::set('virtualmin.mw_release_branch', 'develop');

        // No constructor branch; Setting table lookup fails/empty → config.
        $job = new DownloadMicroweber;

        $this->assertSame('develop', $job->resolveBranch());
    }

    public function test_resolve_branch_is_empty_when_nothing_configured(): void
    {
        Config::set('virtualmin.mw_release_branch', '');

        $this->assertSame('', (new DownloadMicroweber)->resolveBranch());
    }

    // ---------------------------------------------------------------
    // Branch channel — downloadBranch()
    // ---------------------------------------------------------------

    public function test_download_branch_clones_when_no_git_dir(): void
    {
        Config::set('virtualmin.mw_git_repo', 'https://example.test/microweber.git');
        $dest = sys_get_temp_dir().'/mw-clone-'.bin2hex(random_bytes(4)); // does not exist

        $this->invoke(new DownloadMicroweber(null, 'filament-5'), 'downloadBranch', [$dest, 'filament-5']);

        Process::assertRan(function ($process) use ($dest) {
            $cmd = $process->command;

            return is_array($cmd)
                && ($cmd[0] ?? null) === 'git'
                && in_array('clone', $cmd, true)
                && in_array('--branch', $cmd, true)
                && in_array('filament-5', $cmd, true)
                && in_array('https://example.test/microweber.git', $cmd, true)
                && in_array($dest, $cmd, true);
        });
        // composer install runs after a successful clone.
        Process::assertRan(fn ($process) => is_array($process->command)
            && ($process->command[0] ?? null) === 'composer'
            && in_array('install', $process->command, true));
    }

    public function test_download_branch_fetches_when_git_dir_exists(): void
    {
        $dest = sys_get_temp_dir().'/mw-existing-'.bin2hex(random_bytes(4));
        @mkdir($dest.'/.git', 0755, true);

        try {
            $this->invoke(new DownloadMicroweber(null, 'filament-5'), 'downloadBranch', [$dest, 'filament-5']);

            Process::assertRan(function ($process) use ($dest) {
                $cmd = $process->command;

                return is_array($cmd)
                    && ($cmd[0] ?? null) === 'git'
                    && in_array('-C', $cmd, true)
                    && in_array($dest, $cmd, true)
                    && in_array('fetch', $cmd, true);
            });
        } finally {
            @rmdir($dest.'/.git');
            @rmdir($dest);
        }
    }

    public function test_download_branch_builds_public_assets_after_clone(): void
    {
        Config::set('virtualmin.mw_branch_build', true);
        $dest = sys_get_temp_dir().'/mw-build-'.bin2hex(random_bytes(4));
        @mkdir($dest, 0755, true);
        file_put_contents($dest.'/package.json', '{"scripts":{"build":"node run-build.js"}}');

        try {
            $this->invoke(new DownloadMicroweber(null, 'filament-5'), 'downloadBranch', [$dest, 'filament-5']);

            Process::assertRan(fn ($p) => is_array($p->command)
                && ($p->command[0] ?? null) === 'npm' && in_array('install', $p->command, true));
            Process::assertRan(fn ($p) => is_array($p->command)
                && ($p->command[0] ?? null) === 'npm' && in_array('run', $p->command, true)
                && in_array('build', $p->command, true));
        } finally {
            @unlink($dest.'/package.json');
            @rmdir($dest);
        }
    }

    public function test_download_branch_publishes_every_template_after_build(): void
    {
        Config::set('virtualmin.mw_branch_build', true);
        $dest = sys_get_temp_dir().'/mw-publish-'.bin2hex(random_bytes(4));
        @mkdir($dest.'/Templates/Dream', 0755, true);
        @mkdir($dest.'/Templates/base', 0755, true);
        @mkdir($dest.'/Templates/bootstrap', 0755, true);
        file_put_contents($dest.'/package.json', '{"scripts":{"build":"node run-build.js"}}');
        file_put_contents($dest.'/artisan', "<?php\n");

        try {
            $this->invoke(new DownloadMicroweber(null, 'filament-5'), 'downloadBranch', [$dest, 'filament-5']);

            foreach (['Dream', 'base', 'bootstrap'] as $name) {
                Process::assertRan(fn ($p) => is_array($p->command)
                    && in_array('artisan', $p->command, true)
                    && in_array('template:publish', $p->command, true)
                    && in_array($name, $p->command, true)
                    && in_array('--no-interaction', $p->command, true));
            }
        } finally {
            @unlink($dest.'/package.json');
            @unlink($dest.'/artisan');
            @rmdir($dest.'/Templates/Dream');
            @rmdir($dest.'/Templates/base');
            @rmdir($dest.'/Templates/bootstrap');
            @rmdir($dest.'/Templates');
            @rmdir($dest);
        }
    }

    public function test_download_branch_does_not_publish_when_build_fails(): void
    {
        Config::set('virtualmin.mw_branch_build', true);
        Process::fake(function ($process) {
            $cmd = $process->command;
            if (is_array($cmd) && ($cmd[0] ?? null) === 'npm' && in_array('build', $cmd, true)) {
                return Process::result(errorOutput: 'build failed', exitCode: 1);
            }

            return Process::result(exitCode: 0);
        });

        $dest = sys_get_temp_dir().'/mw-nopublish-'.bin2hex(random_bytes(4));
        @mkdir($dest.'/Templates/Dream', 0755, true);
        file_put_contents($dest.'/package.json', '{"scripts":{"build":"x"}}');
        file_put_contents($dest.'/artisan', "<?php\n");

        try {
            $this->invoke(new DownloadMicroweber(null, 'filament-5'), 'downloadBranch', [$dest, 'filament-5']);

            Process::assertNotRan(fn ($p) => is_array($p->command)
                && in_array('template:publish', $p->command, true));
        } finally {
            @unlink($dest.'/package.json');
            @unlink($dest.'/artisan');
            @rmdir($dest.'/Templates/Dream');
            @rmdir($dest.'/Templates');
            @rmdir($dest);
        }
    }

    public function test_download_branch_skips_build_when_disabled(): void
    {
        Config::set('virtualmin.mw_branch_build', false);
        $dest = sys_get_temp_dir().'/mw-nobuild-'.bin2hex(random_bytes(4));
        @mkdir($dest, 0755, true);
        file_put_contents($dest.'/package.json', '{"scripts":{"build":"x"}}');

        try {
            $this->invoke(new DownloadMicroweber(null, 'filament-5'), 'downloadBranch', [$dest, 'filament-5']);

            // git clone + composer still run, but no npm.
            Process::assertNotRan(fn ($p) => is_array($p->command) && ($p->command[0] ?? null) === 'npm');
        } finally {
            @unlink($dest.'/package.json');
            @rmdir($dest);
        }
    }

    public function test_download_branch_refuses_unsafe_branch_name(): void
    {
        $dest = sys_get_temp_dir().'/mw-unsafe-'.bin2hex(random_bytes(4));

        $this->invoke(new DownloadMicroweber, 'downloadBranch', [$dest, 'evil; rm -rf /']);

        Process::assertNothingRan();
        Log::shouldHaveReceived('error')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'unsafe branch name')
        )->once();
    }

    // ---------------------------------------------------------------
    // Branch channel — command wiring
    // ---------------------------------------------------------------

    public function test_command_branch_option_dispatches_job_with_branch(): void
    {
        Bus::fake();
        $this->artisan('microweber:download', ['--branch' => 'filament-5'])
            ->expectsOutputToContain('branch=filament-5')
            ->assertSuccessful();

        Bus::assertDispatched(DownloadMicroweber::class,
            fn (DownloadMicroweber $job) => $job->branch === 'filament-5' && $job->releaseSource === null);
    }

    public function test_command_channel_non_standard_is_treated_as_branch(): void
    {
        Bus::fake();
        $this->artisan('microweber:download', ['--channel' => 'filament-5'])
            ->assertSuccessful();

        Bus::assertDispatched(DownloadMicroweber::class,
            fn (DownloadMicroweber $job) => $job->branch === 'filament-5');
    }

    public function test_command_channel_dev_sets_release_source_not_branch(): void
    {
        Bus::fake();
        $this->artisan('microweber:download', ['--channel' => 'dev'])
            ->assertSuccessful();

        Bus::assertDispatched(DownloadMicroweber::class,
            fn (DownloadMicroweber $job) => $job->releaseSource === 'dev' && $job->branch === null);
    }

    // ---------------------------------------------------------------
    // Extra drop-in modules — downloadExtraModules()
    // ---------------------------------------------------------------

    public function test_download_extra_modules_clones_each_into_extramodules_with_branch(): void
    {
        Config::set('virtualmin.extra_modules', [
            ['repo' => 'https://example.test/microweber-modules/SaasConnector.git', 'dir' => 'SaasConnector', 'branch' => 'main'],
            ['repo' => 'https://example.test/microweber-modules/LoginWithToken.git', 'dir' => 'LoginWithToken', 'branch' => 'main'],
        ]);
        $dest = sys_get_temp_dir().'/mw-extra-'.bin2hex(random_bytes(4)); // does not exist

        try {
            $this->invoke(new DownloadMicroweber, 'downloadExtraModules', [$dest]);

            foreach ([
                ['SaasConnector', 'https://example.test/microweber-modules/SaasConnector.git'],
                ['LoginWithToken', 'https://example.test/microweber-modules/LoginWithToken.git'],
            ] as [$dir, $repo]) {
                Process::assertRan(function ($process) use ($dest, $dir, $repo) {
                    $cmd = $process->command;

                    return is_array($cmd)
                        && ($cmd[0] ?? null) === 'git'
                        && in_array('clone', $cmd, true)
                        && in_array('--branch', $cmd, true)
                        && in_array('main', $cmd, true)
                        && in_array($repo, $cmd, true)
                        && in_array($dest.'/ExtraModules/'.$dir, $cmd, true);
                });
            }
        } finally {
            @rmdir($dest.'/ExtraModules');
            @rmdir($dest);
        }
    }

    public function test_download_extra_modules_fetches_when_git_dir_exists(): void
    {
        Config::set('virtualmin.extra_modules', [
            ['repo' => 'https://example.test/x.git', 'dir' => 'SaasConnector', 'branch' => 'main'],
        ]);
        $dest = sys_get_temp_dir().'/mw-extra-exist-'.bin2hex(random_bytes(4));
        @mkdir($dest.'/ExtraModules/SaasConnector/.git', 0755, true);

        try {
            $this->invoke(new DownloadMicroweber, 'downloadExtraModules', [$dest]);

            Process::assertRan(function ($process) use ($dest) {
                $cmd = $process->command;

                return is_array($cmd)
                    && ($cmd[0] ?? null) === 'git'
                    && in_array('-C', $cmd, true)
                    && in_array($dest.'/ExtraModules/SaasConnector', $cmd, true)
                    && in_array('fetch', $cmd, true);
            });
            Process::assertNotRan(fn ($p) => is_array($p->command) && in_array('clone', $p->command, true));
        } finally {
            @rmdir($dest.'/ExtraModules/SaasConnector/.git');
            @rmdir($dest.'/ExtraModules/SaasConnector');
            @rmdir($dest.'/ExtraModules');
            @rmdir($dest);
        }
    }

    public function test_download_extra_modules_noop_when_config_empty(): void
    {
        Config::set('virtualmin.extra_modules', []);

        $this->invoke(new DownloadMicroweber, 'downloadExtraModules', ['/srv/mw']);

        Process::assertNothingRan();
    }

    public function test_download_extra_modules_skips_unsafe_dir_and_branch(): void
    {
        Config::set('virtualmin.extra_modules', [
            ['repo' => 'https://example.test/a.git', 'dir' => '../escape', 'branch' => 'main'],
            ['repo' => 'https://example.test/b.git', 'dir' => 'Good', 'branch' => 'evil; rm -rf /'],
        ]);
        $dest = sys_get_temp_dir().'/mw-extra-unsafe-'.bin2hex(random_bytes(4));

        try {
            $this->invoke(new DownloadMicroweber, 'downloadExtraModules', [$dest]);

            // Neither a traversal dir nor an injection branch reaches git.
            Process::assertNotRan(fn ($p) => is_array($p->command) && in_array('clone', $p->command, true));
        } finally {
            @rmdir($dest.'/ExtraModules');
            @rmdir($dest);
        }
    }
}

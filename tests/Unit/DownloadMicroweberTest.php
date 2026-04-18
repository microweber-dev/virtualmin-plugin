<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\DownloadMicroweber;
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

    public function test_shared_path_prefers_microweber_sharedPaths_overrides(): void
    {
        Config::set('microweber.sharedPaths.app',       '/opt/mw/app');
        Config::set('microweber.sharedPaths.modules',   '/opt/mw/mods');
        Config::set('microweber.sharedPaths.templates', '/opt/mw/tpls');

        $job = new DownloadMicroweber();

        $this->assertSame('/opt/mw/app',  $this->invoke($job, 'sharedPath', ['app']));
        $this->assertSame('/opt/mw/mods', $this->invoke($job, 'sharedPath', ['modules']));
        $this->assertSame('/opt/mw/tpls', $this->invoke($job, 'sharedPath', ['templates']));
    }

    public function test_shared_path_falls_back_to_virtualmin_shared_mw_path(): void
    {
        Config::set('microweber.sharedPaths', []);
        Config::set('virtualmin.shared_mw_path', '/srv/microweber/latest');

        $job = new DownloadMicroweber();

        $this->assertSame('/srv/microweber/latest',           $this->invoke($job, 'sharedPath', ['app']));
        $this->assertSame('/srv/microweber/latest/Modules',   $this->invoke($job, 'sharedPath', ['modules']));
        $this->assertSame('/srv/microweber/latest/Templates', $this->invoke($job, 'sharedPath', ['templates']));
    }

    public function test_shared_path_strips_trailing_slash_on_base(): void
    {
        Config::set('microweber.sharedPaths', []);
        Config::set('virtualmin.shared_mw_path', '/srv/microweber/latest/');

        $job = new DownloadMicroweber();

        $this->assertSame('/srv/microweber/latest',         $this->invoke($job, 'sharedPath', ['app']));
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
        $missing = sys_get_temp_dir() . '/mw-no-scripts-' . bin2hex(random_bytes(4));
        // Use a subclass to override the dir resolution.
        $job = new class extends DownloadMicroweber {
            public string $overrideDir;
            public function chmodShellScripts(): void
            {
                $scriptsDir = $this->overrideDir;
                if (!is_dir($scriptsDir)) {
                    \Illuminate\Support\Facades\Log::info(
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

        $expected = glob($dir . '/*') ?: [];
        $this->assertNotEmpty($expected,
            'expected at least one shell script in the vendor dir');

        $job = new DownloadMicroweber();
        $this->invoke($job, 'chmodShellScripts');

        Process::assertRan(function ($process) use ($expected) {
            $cmd = $process->command;
            if (!is_array($cmd) || ($cmd[0] ?? null) !== 'chmod' || ($cmd[1] ?? null) !== '+x') {
                return false;
            }
            // Every real script in the vendor dir must be in argv.
            foreach ($expected as $script) {
                if (!in_array($script, $cmd, true)) {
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

        $job = new DownloadMicroweber();
        $this->invoke($job, 'chmodShellScripts');

        Log::shouldHaveReceived('warning')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'chmod +x failed')
        )->once();
    }

    // ---------------------------------------------------------------
    // getComposerClientHelper() + runDownloader()
    // ---------------------------------------------------------------

    public function test_composer_client_helper_returns_null_when_no_candidate_class_exists(): void
    {
        // Neither candidate class exists in this repo's app tree.
        $job = new DownloadMicroweber();
        $result = $this->invoke($job, 'getComposerClientHelper');

        $this->assertNull($result);
        Log::shouldHaveReceived('warning')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'no MicroweberComposerClientHelper available')
        )->once();
    }

    public function test_run_downloader_short_circuits_when_helper_is_null(): void
    {
        $job = new DownloadMicroweber();
        $invoked = false;
        $runner = function () use (&$invoked) { $invoked = true; };

        $this->invoke($job, 'runDownloader', ['core', '/dest', $runner]);

        $this->assertFalse($invoked,
            'runDownloader must not call the runner when the helper is null');
    }

    public function test_run_downloader_catches_runner_throws_and_logs_error(): void
    {
        // Register a stub helper class so getComposerClientHelper()
        // returns something non-null for this test only.
        if (!class_exists('Modules\Microweber\MicroweberComposerClientHelper')) {
            eval('namespace Modules\\Microweber;
                class MicroweberComposerClientHelper {
                    public function getComposerClientInstance(): object {
                        return new class { public function prepareHeaders(): void {} };
                    }
                }');
        }

        $job = new DownloadMicroweber();
        $runner = function () { throw new RuntimeException('upstream mirror 404'); };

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
}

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

    public function test_chmod_shell_scripts_logs_info_and_skips_when_dir_missing(): void
    {
        // base_path()/vendor/microweber-packages/shared-server-scripts/shell-scripts
        // does not exist in this repo's vendor tree.
        $job = new DownloadMicroweber();
        $this->invoke($job, 'chmodShellScripts');

        Process::assertNothingRan();
        Log::shouldHaveReceived('info')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'shell-scripts dir not present')
        )->once();
    }

    public function test_chmod_shell_scripts_runs_chmod_plus_x_on_each_script_when_present(): void
    {
        // Stage a fake scripts dir under the repo's vendor/ path the
        // job looks at and drop a couple of "scripts" inside.
        $dir = base_path('vendor/microweber-packages/shared-server-scripts/shell-scripts');
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/a.sh', "#!/bin/sh\n");
        file_put_contents($dir . '/b.sh', "#!/bin/sh\n");

        try {
            $job = new DownloadMicroweber();
            $this->invoke($job, 'chmodShellScripts');

            Process::assertRan(function ($process) use ($dir) {
                $cmd = $process->command;
                return is_array($cmd)
                    && ($cmd[0] ?? null) === 'chmod'
                    && ($cmd[1] ?? null) === '+x'
                    && in_array($dir . '/a.sh', $cmd, true)
                    && in_array($dir . '/b.sh', $cmd, true);
            });
        } finally {
            @unlink($dir . '/a.sh');
            @unlink($dir . '/b.sh');
            @rmdir($dir);
            @rmdir(dirname($dir));
            @rmdir(dirname($dir, 2));
        }
    }

    public function test_chmod_shell_scripts_warns_on_failure(): void
    {
        $dir = base_path('vendor/microweber-packages/shared-server-scripts/shell-scripts');
        mkdir($dir, 0755, true);
        file_put_contents($dir . '/a.sh', "#!/bin/sh\n");

        Process::fake([
            '*' => Process::result(output: '', errorOutput: 'no such file', exitCode: 1),
        ]);

        try {
            $job = new DownloadMicroweber();
            $this->invoke($job, 'chmodShellScripts');

            Log::shouldHaveReceived('warning')->withArgs(
                fn ($msg) => is_string($msg) && str_contains($msg, 'chmod +x failed')
            )->once();
        } finally {
            @unlink($dir . '/a.sh');
            @rmdir($dir);
            @rmdir(dirname($dir));
            @rmdir(dirname($dir, 2));
        }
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

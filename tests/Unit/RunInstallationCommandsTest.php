<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\RunInstallationCommands;
use App\Models\MicroweberInstallation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Unit tests for the bulk utilities job.
 *
 * Pins the routing + argv + skip-conditions contract for
 * `App\Jobs\RunInstallationCommands` — the job the Filament
 * Utilities page dispatches to run `cache:clear`, `composer:dump`,
 * `microweber:vendor-assets-symlink` etc. across every Microweber
 * install (or a single target when installationId is set).
 *
 * Real shell-outs are replaced with Process::fake() so we assert
 * the exact argv without spawning any subprocess.
 */
class RunInstallationCommandsTest extends TestCase
{
    use RefreshDatabase;

    protected string $installPath;

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
        Process::fake();

        // Lay down a temp install dir with the marker files the job
        // guards against (artisan + composer.json). The job's Process
        // calls are all faked so nothing actually executes in here.
        $this->installPath = sys_get_temp_dir() . '/mw-run-cmd-' . bin2hex(random_bytes(4));
        mkdir($this->installPath . '/storage', 0755, true);
        mkdir($this->installPath . '/public/storage', 0755, true);
        file_put_contents($this->installPath . '/artisan',       "#!/usr/bin/env php\n");
        file_put_contents($this->installPath . '/composer.json', "{}\n");
    }

    protected function tearDown(): void
    {
        if (is_dir($this->installPath)) {
            // Recursive rmdir without shelling out.
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->installPath, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getRealPath()) : unlink($f->getRealPath());
            }
            rmdir($this->installPath);
        }
        parent::tearDown();
    }

    protected function makeInstallation(array $overrides = []): MicroweberInstallation
    {
        return MicroweberInstallation::create(array_merge([
            'domain_name'       => 'example.com',
            'system_username'   => 'example',
            'home_directory'    => dirname($this->installPath),
            'installation_path' => $this->installPath,
            'installation_type' => MicroweberInstallation::TYPE_SYMLINK,
            'language'          => 'en',
        ], $overrides));
    }

    public function test_no_installations_logs_info_and_returns(): void
    {
        (new RunInstallationCommands('cache:clear'))->handle();

        Process::assertNothingRan();
        Log::shouldHaveReceived('info')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'no installations matched')
        )->once();
    }

    public function test_cache_clear_runs_as_artisan_with_sudo_argv(): void
    {
        $installation = $this->makeInstallation();

        (new RunInstallationCommands('cache:clear'))->handle();

        Process::assertRan(function ($process) use ($installation) {
            $cmd = $process->command;
            return is_array($cmd)
                && ($cmd[0] ?? null) === 'sudo'
                && ($cmd[1] ?? null) === '-u'
                && ($cmd[2] ?? null) === $installation->system_username
                && ($cmd[3] ?? null) === '-H'
                && ($cmd[4] ?? null) === 'php'
                && ($cmd[5] ?? null) === $this->installPath . '/artisan'
                && ($cmd[6] ?? null) === 'cache:clear';
        });
    }

    public function test_microweber_specific_commands_route_through_artisan(): void
    {
        $this->makeInstallation();

        (new RunInstallationCommands('microweber:vendor-assets-symlink'))->handle();

        Process::assertRan(function ($process) {
            $cmd = $process->command;
            return is_array($cmd)
                && in_array('php', $cmd, true)
                && in_array('microweber:vendor-assets-symlink', $cmd, true);
        });
    }

    public function test_composer_dump_routes_through_composer_dump_autoload(): void
    {
        $this->makeInstallation();

        (new RunInstallationCommands('composer:dump'))->handle();

        Process::assertRan(function ($process) {
            $cmd = $process->command;
            return is_array($cmd)
                && ($cmd[4] ?? null) === 'composer'
                && ($cmd[5] ?? null) === 'dump-autoload';
        });
    }

    public function test_composer_publish_assets_routes_through_composer_publish_assets(): void
    {
        $this->makeInstallation();

        (new RunInstallationCommands('composer:publish-assets'))->handle();

        Process::assertRan(function ($process) {
            $cmd = $process->command;
            return is_array($cmd)
                && ($cmd[4] ?? null) === 'composer'
                && ($cmd[5] ?? null) === 'publish-assets';
        });
    }

    public function test_unknown_command_falls_through_to_artisan(): void
    {
        $this->makeInstallation();

        (new RunInstallationCommands('config:cache'))->handle();

        // Default branch → artisan, not composer.
        Process::assertRan(function ($process) {
            $cmd = $process->command;
            return is_array($cmd) && in_array('php', $cmd, true)
                && in_array('config:cache', $cmd, true);
        });
        Process::assertNotRan(function ($process) {
            $cmd = $process->command;
            return is_array($cmd) && ($cmd[4] ?? null) === 'composer';
        });
    }

    public function test_installation_id_targets_only_that_row(): void
    {
        $a = $this->makeInstallation(['domain_name' => 'a.example.com']);
        $b = $this->makeInstallation(['domain_name' => 'b.example.com']);

        (new RunInstallationCommands('cache:clear', $b->id))->handle();

        // We should see exactly one artisan invocation — for b only.
        // Our fake sees chown + chmod runs for b as well, but only one
        // `sudo -u <user> -H php artisan cache:clear`.
        $artisanRuns = 0;
        Process::assertRan(function ($process) use (&$artisanRuns) {
            $cmd = $process->command;
            if (is_array($cmd) && in_array('cache:clear', $cmd, true)) {
                $artisanRuns++;
                return true;
            }
            return false;
        });
        $this->assertSame(1, $artisanRuns,
            'expected exactly one cache:clear invocation when filtering by installation id');
    }

    public function test_missing_system_username_skips_with_warning(): void
    {
        // system_username has a NOT NULL constraint; empty string
        // triggers the same skip branch in the job.
        $this->makeInstallation(['system_username' => '']);

        (new RunInstallationCommands('cache:clear'))->handle();

        Process::assertNothingRan();
        Log::shouldHaveReceived('warning')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'no system_username')
        )->once();
    }

    public function test_missing_install_directory_skips_with_warning(): void
    {
        $this->makeInstallation(['installation_path' => '/nonexistent/path']);

        (new RunInstallationCommands('cache:clear'))->handle();

        Process::assertNothingRan();
        Log::shouldHaveReceived('warning')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'install path missing')
        )->once();
    }

    public function test_fixes_ownership_and_permissions_after_each_run(): void
    {
        $this->makeInstallation();

        (new RunInstallationCommands('cache:clear'))->handle();

        // chown -R example:example <installPath>
        Process::assertRan(function ($process) {
            $cmd = $process->command;
            return is_array($cmd)
                && $cmd[0] === 'chown'
                && $cmd[1] === '-R'
                && $cmd[2] === 'example:example'
                && $cmd[3] === $this->installPath;
        });
        // chmod -R 775 on both storage + public/storage
        Process::assertRan(function ($process) {
            $cmd = $process->command;
            return is_array($cmd) && $cmd[0] === 'chmod' && $cmd[1] === '-R'
                && $cmd[2] === '775' && $cmd[3] === $this->installPath . '/storage';
        });
        Process::assertRan(function ($process) {
            $cmd = $process->command;
            return is_array($cmd) && $cmd[0] === 'chmod' && $cmd[1] === '-R'
                && $cmd[2] === '775' && $cmd[3] === $this->installPath . '/public/storage';
        });
    }

    public function test_per_install_failure_is_logged_and_loop_continues(): void
    {
        // Make every Process call fail, so BOTH installs' artisan
        // shell-outs throw and the loop's catch must log + keep going
        // instead of aborting the whole batch.
        Process::fake([
            '*' => Process::result(
                output: 'boom',
                errorOutput: 'simulated failure',
                exitCode: 1,
            ),
        ]);

        $this->makeInstallation(['domain_name' => 'a.example.com']);
        $this->makeInstallation(['domain_name' => 'b.example.com']);

        (new RunInstallationCommands('cache:clear'))->handle();

        Log::shouldHaveReceived('error')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'failed for a.example.com')
        )->atLeast()->once();
        Log::shouldHaveReceived('error')->withArgs(
            fn ($msg) => is_string($msg) && str_contains($msg, 'failed for b.example.com')
        )->atLeast()->once();
    }
}

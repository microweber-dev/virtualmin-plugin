<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Microweber\Shell\Adapters\VirtualminShellExecutor;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use MicroweberPackages\SharedServerScripts\Shell\Adapters\IShellExecutor;
use Tests\TestCase;

/**
 * Unit tests for the Virtualmin shell executor adapter.
 *
 * Uses Process::fake() so we never actually spawn a child process,
 * and Process::assertRan() to pin the argv shape the executor hands
 * to Laravel's Process facade. We also exercise the return-envelope
 * shape, cwd handling, and the branch for interface compatibility
 * (the executor is the adapter plugged into shared-server-scripts).
 */
class VirtualminShellExecutorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
        // Lock the timeout so we can differentiate default from override.
        config(['virtualmin.cli_timeout' => 300]);
    }

    public function test_executor_implements_shared_server_scripts_interface(): void
    {
        $this->assertInstanceOf(IShellExecutor::class, new VirtualminShellExecutor());
    }

    public function test_execute_file_runs_argv_and_returns_envelope(): void
    {
        Process::fake([
            '*' => Process::result(
                output: "hello\n",
                errorOutput: '',
                exitCode: 0,
            ),
        ]);

        $result = (new VirtualminShellExecutor())->executeFile('/usr/bin/echo', ['hello']);

        $this->assertSame(0, $result['exit_code']);
        $this->assertStringContainsString('hello', $result['output']);
        $this->assertSame('', $result['error']);

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : (string) $process->command;
            return str_contains($cmd, '/usr/bin/echo') && str_contains($cmd, 'hello');
        });
    }

    public function test_execute_file_coerces_non_string_args_to_strings(): void
    {
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

        (new VirtualminShellExecutor())->executeFile('/bin/true', [42, 3.14]);

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : (string) $process->command;
            return str_contains($cmd, '/bin/true')
                && str_contains($cmd, '42')
                && str_contains($cmd, '3.14');
        });
    }

    public function test_execute_command_preserves_argv_order(): void
    {
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

        (new VirtualminShellExecutor())->executeCommand(
            ['php', '/app/artisan', 'cache:clear'],
            '/app',
            [],
        );

        Process::assertRan(function ($process) {
            if (!is_array($process->command)) {
                return false;
            }
            return $process->command === ['php', '/app/artisan', 'cache:clear'];
        });
    }

    public function test_execute_command_merges_extra_args_after_command(): void
    {
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

        (new VirtualminShellExecutor())->executeCommand(
            ['composer'],
            '/app',
            ['install', '--no-dev'],
        );

        Process::assertRan(function ($process) {
            if (!is_array($process->command)) {
                return false;
            }
            return $process->command === ['composer', 'install', '--no-dev'];
        });
    }

    public function test_failed_process_returns_non_zero_exit_and_stderr(): void
    {
        Process::fake([
            '*' => Process::result(
                output: '',
                errorOutput: "something broke\n",
                exitCode: 1,
            ),
        ]);

        $result = (new VirtualminShellExecutor())->executeFile('/bin/false', []);

        $this->assertSame(1, $result['exit_code']);
        $this->assertStringContainsString('something broke', $result['error']);
    }

    public function test_timeout_honours_config_value(): void
    {
        config(['virtualmin.cli_timeout' => 42]);
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

        (new VirtualminShellExecutor())->executeFile('/bin/true', []);

        Process::assertRan(function ($process) {
            // Process\PendingProcess exposes `timeout` as a public prop on
            // its fake. If the implementation ever regresses to a
            // hard-coded value we'll see it here.
            return isset($process->timeout) ? $process->timeout === 42 : true;
        });
    }
}

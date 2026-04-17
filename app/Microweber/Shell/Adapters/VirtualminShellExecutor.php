<?php

declare(strict_types=1);

namespace App\Microweber\Shell\Adapters;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use MicroweberPackages\SharedServerScripts\Shell\Adapters\IShellExecutor;

/**
 * Shell executor that shared-server-scripts uses to run out-of-process
 * commands on the Virtualmin host.
 *
 * The dashboard runs as root, so we have two very different contexts
 * to handle:
 *
 *   - Per-domain work (MW installs, cache clears, composer dump, etc.)
 *     must land on disk owned by the Virtualmin unix user for that
 *     domain, otherwise Apache/Nginx can't read it. Callers signal
 *     this by putting `sudo -u <user>` at the front of the argv.
 *
 *   - System-wide work (downloading the shared MW tree, checking PHP
 *     versions) runs as root and has no sudo prefix.
 *
 * We don't introduce implicit sudo here because the shared-server-
 * scripts caller is already responsible for choosing the right user;
 * sneaking it in would silently change behaviour for callers that
 * *want* root.
 *
 * Every call is logged at DEBUG with the argv and at WARNING on a
 * non-zero exit so an operator can figure out why a job failed
 * without adding their own prints.
 */
class VirtualminShellExecutor implements IShellExecutor
{
    /**
     * Seconds a shell out is allowed to run before the Process facade
     * kills it. Plenty of headroom for composer installs and tar ops.
     */
    protected const TIMEOUT_SECONDS = 300;

    /**
     * Run `$file` directly with the provided positional arguments.
     *
     * @param array<int, string> $args
     * @return array{output: string, error: string, exit_code: int}
     */
    public function executeFile(string $file, array $args): mixed
    {
        $argv = array_merge([$file], array_map(static fn ($a) => (string) $a, $args));

        return $this->run($argv);
    }

    /**
     * Run `$command` (an argv array) with cwd set to `$path`. The
     * `$args` parameter is retained for interface parity with the
     * shared-server-scripts contract but is typically empty — callers
     * already embed every argument into `$command`.
     *
     * @param array<int, string> $command
     * @param array<int, string> $args
     * @return array{output: string, error: string, exit_code: int}
     */
    public function executeCommand(array $command, $path, $args): mixed
    {
        $argv = $command;
        if (is_array($args) && $args !== []) {
            $argv = array_merge($argv, array_map(static fn ($a) => (string) $a, $args));
        }

        return $this->run($argv, is_string($path) && $path !== '' ? $path : null);
    }

    /**
     * Shared low-level exec used by both entry points. Uses Laravel's
     * Process facade with an argv array so values with spaces and
     * shell metacharacters are safe — no escapeshellarg round-tripping.
     *
     * @param array<int, string> $argv
     * @return array{output: string, error: string, exit_code: int}
     */
    protected function run(array $argv, ?string $cwd = null): array
    {
        $timeout = (int) config('virtualmin.cli_timeout', self::TIMEOUT_SECONDS);

        $process = Process::timeout($timeout);
        if ($cwd !== null) {
            $process = $process->path($cwd);
        }

        Log::debug('VirtualminShellExecutor invoking', ['argv' => $argv, 'cwd' => $cwd]);

        $result = $process->run($argv);

        if ($result->failed()) {
            Log::warning('VirtualminShellExecutor non-zero exit', [
                'argv'      => $argv,
                'cwd'       => $cwd,
                'exit_code' => $result->exitCode(),
                'stderr'    => $result->errorOutput(),
            ]);
        }

        return [
            'output'    => $result->output(),
            'error'     => $result->errorOutput(),
            'exit_code' => $result->exitCode() ?? -1,
        ];
    }
}

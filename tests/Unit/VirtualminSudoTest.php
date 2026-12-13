<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\VirtualminCliService;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * Covers VirtualminCliService::sudoPrefix() — the "escalate to root only
 * when not already root" behaviour. The production php-fpm pool runs as
 * root (direct exec), while an operator running artisan as a normal user
 * must transparently get `sudo -n virtualmin …` so the privileged call
 * still succeeds without running the whole app as root.
 *
 * The uid-sensitive 'auto' branch isn't asserted here (it depends on the
 * runner's uid); 'always'/'never' pin the two deterministic ends, which is
 * what buildArgs() ultimately switches on.
 */
class VirtualminSudoTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'virtualmin.cli_path' => 'virtualmin',
            'virtualmin.sudo_path' => 'sudo',
            'virtualmin.cli_timeout' => 120,
        ]);
    }

    public function test_use_sudo_always_prefixes_sudo_dash_n(): void
    {
        config(['virtualmin.use_sudo' => 'always']);
        Process::fake(['*' => Process::result(output: "a.test\n", exitCode: 0)]);

        (new VirtualminCliService)->listDomains();

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : $process->command;

            // sudo -n comes BEFORE the virtualmin binary.
            return str_contains($cmd, 'sudo')
                && str_contains($cmd, '-n')
                && strpos($cmd, 'sudo') < strpos($cmd, 'virtualmin')
                && str_contains($cmd, 'list-domains');
        });
    }

    public function test_use_sudo_never_runs_virtualmin_directly(): void
    {
        config(['virtualmin.use_sudo' => 'never']);
        Process::fake(['*' => Process::result(output: "a.test\n", exitCode: 0)]);

        (new VirtualminCliService)->listDomains();

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : $process->command;

            return ! str_contains($cmd, 'sudo')
                && str_contains($cmd, 'virtualmin')
                && str_contains($cmd, 'list-domains');
        });
    }

    public function test_write_verbs_also_carry_the_sudo_prefix(): void
    {
        // create-domain goes through executeRawAsArray() (no --json), a
        // different path than read verbs — confirm it ALSO escalates so a
        // non-root dashboard can actually provision domains.
        config(['virtualmin.use_sudo' => 'always']);
        Process::fake(['*' => Process::result(output: 'Created', exitCode: 0)]);

        (new VirtualminCliService)->createDomain('x.test', 'pw');

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : $process->command;

            return str_contains($cmd, 'sudo')
                && str_contains($cmd, 'create-domain')
                && strpos($cmd, 'sudo') < strpos($cmd, 'create-domain');
        });
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\VirtualminCliService;
use Illuminate\Support\Facades\Process;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class VirtualminMailAccountTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'virtualmin.cli_path' => 'virtualmin',
            'virtualmin.cli_timeout' => 30,
            'virtualmin.use_sudo' => 'never',
        ]);
    }

    public function test_list_users_parses_json_and_requests_the_domain(): void
    {
        Process::fake([
            '*list-users*' => Process::result(
                output: json_encode([
                    'status' => 'success',
                    'data' => [[
                        'name' => 'info',
                        'values' => [
                            'user' => 'info',
                            'email' => 'info@a.test',
                            'quota' => '1024',
                            'quota_used' => '12',
                            'real' => 'Info Desk',
                        ],
                    ]],
                ]),
                exitCode: 0,
            ),
        ]);

        $rows = (new VirtualminCliService)->listMailUsers('a.test');

        $this->assertSame([[
            'user' => 'info',
            'address' => 'info@a.test',
            'quota' => '1024',
            'usage' => '12',
            'real' => 'Info Desk',
        ]], $rows);

        Process::assertRan(function ($process): bool {
            $cmd = $this->commandOf($process);

            return str_contains($cmd, 'list-users')
                && str_contains($cmd, '--domain')
                && str_contains($cmd, escapeshellarg('a.test'))
                && str_contains($cmd, '--json');
        });
    }

    public function test_create_user_is_mail_only_via_shell_and_omits_json(): void
    {
        Process::fake(['*' => Process::result(output: 'User created', exitCode: 0)]);

        $result = (new VirtualminCliService)->createMailUser('a.test', 'info', 'sek;ret12', '2048');

        $this->assertSame('success', $result['status']);

        Process::assertRan(function ($process): bool {
            $cmd = $this->commandOf($process);

            return str_contains($cmd, 'create-user')
                && ! str_contains($cmd, '--json')
                && ! str_contains($cmd, '--mail-only')
                && str_contains($cmd, escapeshellarg('a.test'))
                && str_contains($cmd, escapeshellarg('info'))
                && str_contains($cmd, escapeshellarg('sek;ret12'))
                && str_contains($cmd, '--shell')
                && str_contains($cmd, escapeshellarg('/dev/null'))
                && str_contains($cmd, escapeshellarg('2048'));
        });
    }

    public function test_modify_user_sends_password_and_quota(): void
    {
        Process::fake(['*' => Process::result(output: 'ok', exitCode: 0)]);

        (new VirtualminCliService)->modifyMailUser('a.test', 'info', 'newpass99', 'UNLIMITED');

        Process::assertRan(function ($process): bool {
            $cmd = $this->commandOf($process);

            return str_contains($cmd, 'modify-user')
                && str_contains($cmd, '--pass')
                && str_contains($cmd, escapeshellarg('newpass99'))
                && str_contains($cmd, '--quota')
                && str_contains($cmd, escapeshellarg('UNLIMITED'))
                && ! str_contains($cmd, '--json');
        });
    }

    public function test_delete_user_sends_domain_and_user_only(): void
    {
        Process::fake(['*' => Process::result(output: 'deleted', exitCode: 0)]);

        (new VirtualminCliService)->deleteMailUser('a.test', 'info');

        Process::assertRan(function ($process): bool {
            $cmd = $this->commandOf($process);

            return str_contains($cmd, 'delete-user')
                && str_contains($cmd, escapeshellarg('a.test'))
                && str_contains($cmd, escapeshellarg('info'));
        });
    }

    public function test_alias_commands_use_from_and_to(): void
    {
        Process::fake([
            '*list-aliases*' => Process::result(
                output: json_encode([
                    'status' => 'success',
                    'data' => [[
                        'values' => ['from' => 'sales', 'to' => ['bob@a.test']],
                    ]],
                ]),
                exitCode: 0,
            ),
            '*' => Process::result(output: 'ok', exitCode: 0),
        ]);

        $svc = new VirtualminCliService;
        $aliases = $svc->listMailAliases('a.test');
        $this->assertSame([['from' => 'sales', 'to' => 'bob@a.test']], $aliases);

        $svc->createMailAlias('a.test', 'sales', 'bob@a.test');
        $svc->deleteMailAlias('a.test', 'sales');

        Process::assertRan(function ($process): bool {
            $cmd = $this->commandOf($process);

            return str_contains($cmd, 'create-alias')
                && str_contains($cmd, escapeshellarg('sales'))
                && str_contains($cmd, escapeshellarg('bob@a.test'));
        });
        Process::assertRan(function ($process): bool {
            $cmd = $this->commandOf($process);

            return str_contains($cmd, 'delete-alias')
                && str_contains($cmd, '--from')
                && str_contains($cmd, escapeshellarg('sales'));
        });
    }

    public function test_shell_metacharacters_in_the_user_never_reach_the_process(): void
    {
        Process::fake(['*' => Process::result(output: 'nope', exitCode: 0)]);

        $this->expectException(InvalidArgumentException::class);
        try {
            (new VirtualminCliService)->createMailUser('a.test', 'bob;id', 'sekret123');
        } finally {
            Process::assertNothingRan();
        }
    }

    public function test_a_failed_list_is_an_error_instead_of_an_empty_mailbox_table(): void
    {
        Process::fake([
            '*list-users*' => Process::result(
                output: json_encode(['status' => 'failure', 'error' => 'Domain not found']),
                exitCode: 0,
            ),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Domain not found');
        (new VirtualminCliService)->listMailUsers('a.test');
    }

    public function test_modify_quota_alone_sends_quota_and_not_a_password(): void
    {
        Process::fake(['*' => Process::result(output: 'ok', exitCode: 0)]);

        (new VirtualminCliService)->modifyMailUser('a.test', 'info', null, '4096');

        Process::assertRan(function ($process): bool {
            $cmd = $this->commandOf($process);

            return str_contains($cmd, 'modify-user')
                && str_contains($cmd, '--quota')
                && str_contains($cmd, escapeshellarg('4096'))
                && ! str_contains($cmd, '--pass');
        });
    }

    public function test_modify_without_a_change_does_not_run(): void
    {
        Process::fake(['*' => Process::result(output: 'nope', exitCode: 0)]);

        $this->expectException(InvalidArgumentException::class);
        try {
            (new VirtualminCliService)->modifyMailUser('a.test', 'info', null, null);
        } finally {
            Process::assertNothingRan();
        }
    }

    private function commandOf(object $process): string
    {
        $command = $process->command;

        return is_array($command) ? implode(' ', $command) : (string) $command;
    }
}

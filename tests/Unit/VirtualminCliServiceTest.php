<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\VirtualminCliService;
use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Mocks Laravel's Process facade so every assertion is about the shape
 * of the `virtualmin` argv VirtualminCliService generates plus how it
 * parses the response — never about actually shelling out.
 *
 * Using Process::fake() lets us feed canned output per commandline and
 * inspect the resulting call, which is exactly what we want to pin:
 *
 *   - Arguments are rendered as `--key value` pairs with escapeshellarg.
 *   - `--json` is appended for run() paths and omitted for runRaw().
 *   - Parsing: JSON body → decoded array; otherwise a fallback envelope.
 *   - Individual public methods resolve to the documented subcommand.
 */
class VirtualminCliServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Lock the CLI path + timeout so assertions match the canonical form.
        config([
            'virtualmin.cli_path' => 'virtualmin',
            'virtualmin.cli_timeout' => 120,
        ]);
    }

    public function test_list_domains_invokes_name_only_subcommand(): void
    {
        Process::fake([
            '*list-domains*' => Process::result(
                output: "first.test\nsecond.test\n\n",
                exitCode: 0,
            ),
        ]);

        $svc = new VirtualminCliService;
        $domains = $svc->listDomains();

        $this->assertSame(['first.test', 'second.test'], $domains);

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : $process->command;

            return str_contains($cmd, 'virtualmin')
                && str_contains($cmd, 'list-domains')
                && str_contains($cmd, '--name-only');
        });
    }

    public function test_get_domain_returns_null_when_cli_reports_failure_status(): void
    {
        // virtualmin list-domains --json returns valid JSON even for a
        // missing domain — `status:failure` + an `error` line, exit 0.
        // getDomain must treat that as null, not a real domain record.
        Process::fake([
            '*list-domains*' => Process::result(
                output: '{"status":"failure","error":"Virtual server gone.example.com does not exist","command":"list-domains.pl"}',
                exitCode: 0,
            ),
        ]);

        $svc = new VirtualminCliService;
        $this->assertNull($svc->getDomain('gone.example.com'));
    }

    public function test_get_domain_returns_array_for_existing_domain(): void
    {
        Process::fake([
            '*list-domains*' => Process::result(
                output: '{"status":"success","data":[{"name":"a.test"}]}',
                exitCode: 0,
            ),
        ]);

        $svc = new VirtualminCliService;
        $result = $svc->getDomain('a.test');
        $this->assertNotNull($result);
        $this->assertSame('success', $result['status']);
    }

    public function test_get_domain_user_trims_output_and_returns_null_on_empty(): void
    {
        Process::fake([
            '*list-domains*' => Process::sequence()
                ->push(Process::result(output: "alice\n", exitCode: 0))
                ->push(Process::result(output: "   \n", exitCode: 0)),
        ]);

        $svc = new VirtualminCliService;

        $this->assertSame('alice', $svc->getDomainUser('a.test'));
        $this->assertNull($svc->getDomainUser('b.test'));
    }

    public function test_get_php_version_reads_from_list_domains_json(): void
    {
        // getPhpVersion reads the per-domain value from list-domains
        // --json (was previously regexed out of list-php-versions, but
        // that returned the host-wide version list and grabbed the
        // first match — gave the wrong answer on multi-version hosts).
        $payload = [
            'data' => [[
                'name' => 'a.test',
                'values' => ['php_version' => ['8.3']],
            ]],
        ];
        Process::fake([
            '*list-domains*' => Process::result(
                output: json_encode($payload),
                exitCode: 0,
            ),
        ]);

        $this->assertSame('8.3', (new VirtualminCliService)->getPhpVersion('a.test'));
    }

    public function test_get_php_version_returns_null_when_domain_missing(): void
    {
        Process::fake([
            '*list-domains*' => Process::result(
                output: json_encode(['data' => []]),
                exitCode: 0,
            ),
        ]);

        $this->assertNull((new VirtualminCliService)->getPhpVersion('nonexistent.test'));
    }

    public function test_set_php_version_includes_dir_dot_by_default(): void
    {
        // Virtualmin's set-php-directory requires --dir; "." means
        // the document root, which is what operators want for a
        // domain-wide PHP-version switch.
        Process::fake(['*' => Process::result(output: 'OK', exitCode: 0)]);

        $r = (new VirtualminCliService)->setPhpVersion('a.test', '8.4');
        $this->assertSame('success', $r['status']);

        Process::assertRan(function ($pending) {
            $cmd = is_array($pending->command) ? implode(' ', $pending->command) : (string) $pending->command;

            return str_contains($cmd, 'set-php-directory')
                && str_contains($cmd, "'a.test'")
                && str_contains($cmd, "'8.4'")
                && str_contains($cmd, "'.'");
        });
    }

    public function test_set_php_version_accepts_explicit_dir(): void
    {
        Process::fake(['*' => Process::result(output: 'OK', exitCode: 0)]);

        (new VirtualminCliService)->setPhpVersion('a.test', '8.1', '/admin');

        Process::assertRan(function ($pending) {
            $cmd = is_array($pending->command) ? implode(' ', $pending->command) : (string) $pending->command;

            return str_contains($cmd, "'/admin'") && str_contains($cmd, "'8.1'");
        });
    }

    public function test_json_output_is_decoded_into_an_array(): void
    {
        $payload = ['status' => 'success', 'data' => ['domain' => 'x.test']];

        Process::fake([
            '*info*' => Process::result(
                output: json_encode($payload),
                exitCode: 0,
            ),
        ]);

        $svc = new VirtualminCliService;

        $this->assertSame($payload, $svc->getServerInfo());
    }

    public function test_non_json_output_falls_back_to_envelope(): void
    {
        Process::fake([
            '*info*' => Process::result(
                output: 'not-json',
                errorOutput: 'boom',
                exitCode: 2,
            ),
        ]);

        $svc = new VirtualminCliService;
        $result = $svc->getServerInfo();

        $this->assertSame('error', $result['status']);
        $this->assertStringContainsString('not-json', $result['output']);
        $this->assertStringContainsString('boom', $result['error']);
        $this->assertSame(2, $result['exit_code']);
    }

    public function test_create_domain_passes_flags_and_credentials(): void
    {
        Process::fake([
            '*create-domain*' => Process::result(output: 'All done!', exitCode: 0),
        ]);

        $svc = new VirtualminCliService;
        $result = $svc->createDomain('new.test', 's3cr3t');

        // create-domain does not accept --json, so the service uses
        // executeRawAsArray and infers status from exit code.
        $this->assertSame('success', $result['status']);
        $this->assertStringContainsString('All done!', $result['output']);

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : $process->command;

            return str_contains($cmd, 'create-domain')
                && str_contains($cmd, '--domain')
                && str_contains($cmd, 'new.test')
                && str_contains($cmd, '--pass')
                && str_contains($cmd, 's3cr3t')
                && str_contains($cmd, '--web')
                && str_contains($cmd, '--dns')
                && str_contains($cmd, '--dir')
                && str_contains($cmd, '--unix')
                && ! str_contains($cmd, '--json');
        });
    }

    public function test_map_users_to_domains_prefers_the_parent_fqdn(): void
    {
        $payload = json_encode([
            'status' => 'success',
            'data' => [
                [
                    'name' => 'alias.events.sites.microweber.page',
                    'values' => ['username' => ['events']],
                ],
                [
                    'name' => 'events.sites.microweber.page',
                    'values' => [
                        'username' => ['events'],
                        'home' => ['/home/events'],
                    ],
                ],
                [
                    'name' => 'other.sites.microweber.page',
                    'values' => ['user' => 'other'],
                ],
                [
                    'name' => 'not-a-domain',
                    'values' => ['username' => ['skipme']],
                ],
                [
                    'name' => 'home-only.example',
                    'values' => ['home' => ['/home/lonely']],
                ],
            ],
        ]);

        Process::fake([
            '*list-domains*' => Process::result(output: $payload, exitCode: 0),
        ]);

        $map = (new VirtualminCliService)->mapUsersToDomains();

        $this->assertSame('events.sites.microweber.page', $map['events']);
        $this->assertSame('other.sites.microweber.page', $map['other']);
        $this->assertSame('home-only.example', $map['lonely']);
        $this->assertArrayNotHasKey('skipme', $map);

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : (string) $process->command;

            return str_contains($cmd, 'list-domains')
                && str_contains($cmd, '--multiline')
                && str_contains($cmd, '--json')
                && ! str_contains($cmd, '--user');
        });
    }

    public function test_map_users_to_domains_returns_empty_on_failure_status(): void
    {
        Process::fake([
            '*list-domains*' => Process::result(
                output: '{"status":"failure","error":"nope"}',
                exitCode: 0,
            ),
        ]);

        $this->assertSame([], (new VirtualminCliService)->mapUsersToDomains());
    }

    public function test_enable_feature_renders_flag_for_feature_name(): void
    {
        Process::fake([
            '*enable-feature*' => Process::result(output: '{}', exitCode: 0),
        ]);

        $svc = new VirtualminCliService;
        $svc->enableFeature('a.test', 'virtualmin-microweber');

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : $process->command;

            return str_contains($cmd, 'enable-feature')
                && str_contains($cmd, '--domain')
                && str_contains($cmd, 'a.test')
                && str_contains($cmd, '--virtualmin-microweber');
        });
    }

    public function test_list_available_php_versions_parses_table_format(): void
    {
        // Real list-php-versions output (without --multiline) on
        // Virtualmin 7.x ships a header + dashed separator + one
        // row per `<version> <path>` pair. The parser only takes
        // lines whose first column is "\d+\.\d+" so headers don't
        // leak through.
        Process::fake([
            '*list-php-versions*' => Process::result(
                output: implode("\n", [
                    'Version         Path',
                    '--------------- ------------------------------------------------',
                    '7.4             /bin/php-cgi7.4',
                    '8.1             /bin/php-cgi8.1',
                    '8.2             /bin/php-cgi8.2',
                    '8.4             /bin/php-cgi8.4',
                    '',
                ]),
                exitCode: 0,
            ),
        ]);

        $this->assertSame(
            ['7.4', '8.1', '8.2', '8.4'],
            (new VirtualminCliService)->listAvailablePhpVersions(),
        );
    }

    public function test_list_available_php_versions_returns_empty_on_empty_output(): void
    {
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);
        $this->assertSame([], (new VirtualminCliService)->listAvailablePhpVersions());
    }

    /**
     * --json policy audit (see VirtualminCliService docblock):
     * read commands MUST include --json so we get a stable shape;
     * write commands MUST NOT include --json (Virtualmin rejects
     * the flag with "Unknown parameter --json" and exits non-zero).
     * If a future Virtualmin release adds --json to write commands,
     * the failing assertion in the write-side block will be the
     * canary that tells us the policy can change.
     */
    #[DataProvider('readCommandsProvider')]
    public function test_read_commands_pass_json_flag(string $method, array $args, string $expectedSubcommand): void
    {
        Process::fake([
            "*{$expectedSubcommand}*" => Process::result(output: '{}', exitCode: 0),
        ]);

        $svc = new VirtualminCliService;
        $svc->{$method}(...$args);

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : $process->command;

            return str_contains($cmd, '--json');
        });
    }

    public static function readCommandsProvider(): array
    {
        // listDomains() is intentionally NOT here — it uses --name-only
        // for shell-consumable output (mutually exclusive with --json).
        // getDomain() is the JSON read path for one domain.
        return [
            'getDomain' => ['getDomain',     ['a.test'], 'list-domains'],
            'list-plans' => ['listPlans',     [],         'list-plans'],
            'list-databases' => ['listDatabases', ['a.test'], 'list-databases'],
            'info' => ['getServerInfo', [],         'info'],
        ];
    }

    #[DataProvider('writeCommandsProvider')]
    public function test_write_commands_do_not_pass_json_flag(string $method, array $args, string $expectedSubcommand): void
    {
        Process::fake([
            "*{$expectedSubcommand}*" => Process::result(output: 'All done!', exitCode: 0),
        ]);

        $svc = new VirtualminCliService;
        $svc->{$method}(...$args);

        Process::assertRan(function ($process) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : $process->command;

            return ! str_contains($cmd, '--json');
        });
    }

    public static function writeCommandsProvider(): array
    {
        return [
            'create-domain' => ['createDomain',  ['x.test', 'pw'],            'create-domain'],
            'delete-domain' => ['deleteDomain',  ['x.test'],                  'delete-domain'],
            'disable-domain' => ['disableDomain', ['x.test', 'why'],           'disable-domain'],
            'enable-domain' => ['enableDomain',  ['x.test'],                  'enable-domain'],
            'modify-domain' => ['modifyDomain',  ['x.test', ['desc' => 'x']], 'modify-domain'],
            'request-letsencrypt' => ['requestLetsEncrypt', ['x.test'],        'generate-acme-cert'],
        ];
    }
}

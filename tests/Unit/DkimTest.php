<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\CreateVirtualminDomainJob;
use App\Services\VirtualminCliService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Mockery;
use Tests\TestCase;

class DkimTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // VirtualminCliService::generateDkimKey
    // ----------------------------------------------------------------

    public function test_generate_dkim_key_invokes_modify_mail_with_generate_flag(): void
    {
        Process::fake([
            '*' => Process::result(output: 'Adding DKIM records to DNS', exitCode: 0),
        ]);

        $r = (new VirtualminCliService)->generateDkimKey('site.test');

        $this->assertSame('success', $r['status']);
        Process::assertRan(function ($pending) {
            $cmd = is_array($pending->command) ? implode(' ', $pending->command) : (string) $pending->command;

            return str_contains($cmd, 'modify-mail')
                && str_contains($cmd, "'site.test'")
                && str_contains($cmd, '--generate-dkim-key');
        });
    }

    public function test_generate_dkim_key_returns_error_on_non_zero_exit(): void
    {
        Process::fake([
            '*' => Process::result(output: 'Domain not found', exitCode: 1),
        ]);

        $r = (new VirtualminCliService)->generateDkimKey('nonexistent.test');

        $this->assertSame('error', $r['status']);
    }

    // ----------------------------------------------------------------
    // VirtualminCliService::setDkim — server-wide enable/disable
    // ----------------------------------------------------------------

    public function test_set_dkim_enable_passes_enable_flag(): void
    {
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

        $r = (new VirtualminCliService)->setDkim(true);

        $this->assertSame('success', $r['status']);
        Process::assertRan(function ($pending) {
            $cmd = is_array($pending->command) ? implode(' ', $pending->command) : (string) $pending->command;

            return str_contains($cmd, 'set-dkim')
                && str_contains($cmd, '--enable')
                && ! str_contains($cmd, '--disable');
        });
    }

    public function test_set_dkim_disable_passes_disable_flag(): void
    {
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

        (new VirtualminCliService)->setDkim(false);

        Process::assertRan(function ($pending) {
            $cmd = is_array($pending->command) ? implode(' ', $pending->command) : (string) $pending->command;

            return str_contains($cmd, '--disable')
                && ! str_contains($cmd, '--enable');
        });
    }

    public function test_set_dkim_optional_size_bits_flag(): void
    {
        Process::fake(['*' => Process::result(output: '', exitCode: 0)]);

        (new VirtualminCliService)->setDkim(true, 2048);

        Process::assertRan(function ($pending) {
            $cmd = is_array($pending->command) ? implode(' ', $pending->command) : (string) $pending->command;

            return str_contains($cmd, '--size') && str_contains($cmd, "'2048'");
        });
    }

    // ----------------------------------------------------------------
    // CreateVirtualminDomainJob — auto-DKIM after create
    // ----------------------------------------------------------------

    public function test_create_job_calls_generate_dkim_on_success(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')
            ->once()
            ->andReturn(['status' => 'success', 'output' => 'created']);
        $cli->shouldReceive('generateDkimKey')
            ->once()
            ->with('new.test')
            ->andReturn(['status' => 'success']);

        (new CreateVirtualminDomainJob('new.test', 'sekret123'))->handle($cli);

        // Mockery's once() expectations are the real assertions.
        $this->addToAssertionCount(1);
    }

    public function test_create_job_does_not_throw_when_dkim_fails(): void
    {
        // DKIM failure is best-effort — log + continue. Operators
        // can re-run via the Filament Domains DKIM button.
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')
            ->once()
            ->andReturn(['status' => 'success', 'output' => 'created']);
        $cli->shouldReceive('generateDkimKey')
            ->once()
            ->andReturn(['status' => 'error', 'error' => 'DKIM milter not running']);

        // Should NOT throw — domain is created successfully even if
        // DKIM didn't take.
        (new CreateVirtualminDomainJob('partial.test', 'sekret123'))->handle($cli);
        $this->addToAssertionCount(1);
    }

    public function test_create_job_does_not_call_dkim_when_create_failed(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')
            ->once()
            ->andReturn(['status' => 'error', 'error' => 'Domain already exists']);
        // generateDkimKey MUST NOT be called when the create itself
        // failed — there's no domain to sign mail for.
        $cli->shouldNotReceive('generateDkimKey');

        $this->expectException(\RuntimeException::class);
        (new CreateVirtualminDomainJob('dup.test', 'sekret123'))->handle($cli);
    }

    public function test_create_job_failure_message_falls_back_to_stdout_when_stderr_empty(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')
            ->once()
            ->andReturn([
                'status' => 'error',
                'error' => '',
                'output' => 'A domain cannot have an administration user without a home directory',
                'exit_code' => 1,
            ]);
        $cli->shouldNotReceive('generateDkimKey');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('A domain cannot have an administration user without a home directory');

        (new CreateVirtualminDomainJob('broken.test', 'sekret123'))->handle($cli);
    }
}

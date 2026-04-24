<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\CreateVirtualminDomainJob;
use App\Services\VirtualminCliService;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CreateVirtualminDomainJobTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    public function test_handle_calls_create_domain_with_extra_flags(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')
            ->once()
            ->withArgs(function (string $domain, string $password, array $extra) {
                return $domain === 'job.test'
                    && $password === 'sekret'
                    && ($extra['virtualmin-microweber'] ?? null) === true;
            })
            ->andReturn(['status' => 'success', 'output' => 'All done!']);

        $job = new CreateVirtualminDomainJob('job.test', 'sekret', [
            'virtualmin-microweber' => true,
        ]);
        $job->handle($cli);

        $this->assertTrue(true);
    }

    public function test_handle_throws_when_cli_returns_error_status(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')
            ->once()
            ->andReturn(['status' => 'error', 'error' => 'boom', 'exit_code' => 1]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('boom');

        $job = new CreateVirtualminDomainJob('fail.test', 'sekret', []);
        $job->handle($cli);
    }

    public function test_handle_propagates_cli_exception(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')
            ->once()
            ->andThrow(new RuntimeException('CLI exploded'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CLI exploded');

        $job = new CreateVirtualminDomainJob('throw.test', 'sekret', []);
        $job->handle($cli);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}

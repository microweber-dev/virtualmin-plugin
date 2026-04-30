<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Jobs\DeleteVirtualminDomainJob;
use App\Services\VirtualminCliService;
use Illuminate\Support\Facades\Log;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class DeleteVirtualminDomainJobTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    public function test_handle_calls_delete_domain_and_clears_scratch_file(): void
    {
        $domain = 'job-delete.test';
        $dir = (string) config('virtualmin.api_override_dir');
        $path = $dir.'/'.$domain.'.txt';
        @mkdir($dir, 0755, true);
        file_put_contents($path, "template=x\n");
        $this->assertFileExists($path);

        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('deleteDomain')
            ->once()
            ->with($domain)
            ->andReturn(['status' => 'success', 'output' => '.. deleted']);

        (new DeleteVirtualminDomainJob($domain))->handle($cli);

        $this->assertFileDoesNotExist($path);
    }

    public function test_handle_throws_when_cli_returns_error(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('deleteDomain')
            ->once()
            ->andReturn(['status' => 'error', 'error' => 'boom', 'exit_code' => 1]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('boom');

        (new DeleteVirtualminDomainJob('fail.test'))->handle($cli);
    }

    public function test_handle_propagates_cli_exception(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('deleteDomain')->once()->andThrow(new RuntimeException('CLI exploded'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('CLI exploded');

        (new DeleteVirtualminDomainJob('throw.test'))->handle($cli);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}

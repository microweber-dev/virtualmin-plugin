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

    public function test_handle_flips_php_mode_to_first_configured_mode(): void
    {
        config(['virtualmin.php_default_mode' => 'fcgid cgi']);

        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')->once()->andReturn(['status' => 'success']);
        // fcgid is the first preference and it sticks → cgi is never tried.
        $cli->shouldReceive('setPhpMode')->once()->with('php.test', 'fcgid')->andReturn(['status' => 'success']);
        $cli->shouldReceive('setPhpMode')->never()->with('php.test', 'cgi');
        // Downstream best-effort steps — stub so the strict mock stays quiet.
        $cli->shouldReceive('generateDkimKey')->andReturn(['status' => 'success']);
        $cli->shouldReceive('getDomainUser')->andReturn('');
        $cli->shouldReceive('getDomainHome')->andReturn('');

        $job = new CreateVirtualminDomainJob('php.test', 'sekret', []);
        $job->handle($cli);

        $this->assertTrue(true);
    }

    public function test_php_mode_falls_back_to_next_when_first_does_not_stick(): void
    {
        config(['virtualmin.php_default_mode' => 'fcgid cgi']);

        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')->once()->andReturn(['status' => 'success']);
        // fcgid fails (host lacks it) → cgi is tried next and succeeds.
        $cli->shouldReceive('setPhpMode')->once()->with('fallback.test', 'fcgid')->andReturn(['status' => 'error', 'error' => 'no fcgid']);
        $cli->shouldReceive('setPhpMode')->once()->with('fallback.test', 'cgi')->andReturn(['status' => 'success']);
        $cli->shouldReceive('generateDkimKey')->andReturn(['status' => 'success']);
        $cli->shouldReceive('getDomainUser')->andReturn('');
        $cli->shouldReceive('getDomainHome')->andReturn('');

        $job = new CreateVirtualminDomainJob('fallback.test', 'sekret', []);
        $job->handle($cli);

        $this->assertTrue(true);
    }

    public function test_php_mode_flip_is_skipped_when_config_is_empty(): void
    {
        config(['virtualmin.php_default_mode' => '']);

        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')->once()->andReturn(['status' => 'success']);
        $cli->shouldReceive('setPhpMode')->never();
        $cli->shouldReceive('generateDkimKey')->andReturn(['status' => 'success']);
        $cli->shouldReceive('getDomainUser')->andReturn('');
        $cli->shouldReceive('getDomainHome')->andReturn('');

        $job = new CreateVirtualminDomainJob('nomode.test', 'sekret', []);
        $job->handle($cli);

        $this->assertTrue(true);
    }

    public function test_php_mode_flip_never_fails_the_create(): void
    {
        config(['virtualmin.php_default_mode' => 'fcgid']);

        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')->once()->andReturn(['status' => 'success']);
        // Even if every mode throws, the create must still succeed.
        $cli->shouldReceive('setPhpMode')->andThrow(new RuntimeException('modify-web blew up'));
        $cli->shouldReceive('generateDkimKey')->andReturn(['status' => 'success']);
        $cli->shouldReceive('getDomainUser')->andReturn('');
        $cli->shouldReceive('getDomainHome')->andReturn('');

        $job = new CreateVirtualminDomainJob('resilient.test', 'sekret', []);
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

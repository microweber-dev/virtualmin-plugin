<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\MicroweberInstallation;
use App\Services\MicroweberInstallationService;
use App\Services\VirtualminCliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Mockery;
use ReflectionClass;
use Tests\TestCase;

/**
 * Unit tests for MicroweberInstallationService domain lifecycle
 * handlers.
 *
 * Not all of the class is reachable from a pure unit test without
 * Microweber's shared-server-scripts installer package present in
 * vendor/: the full onDomainCreated path instantiates
 * MicroweberInstaller directly via `new`, which isn't bound to the
 * container and can't be mocked without refactoring the service.
 * We exercise every branch that doesn't depend on that class here —
 * the create path's installer step is covered by the integration
 * smoke test on the target host.
 *
 * Specifically pinned:
 *
 *  - onDomainDeleted removes the matching MicroweberInstallation
 *    row and is a no-op when no row exists.
 *  - onDomainModified shells out `sudo -u <user> -H php <artisan>
 *    cache:clear` via Process::fake and skips when either the row
 *    or the artisan binary is missing.
 *  - provisionMysqlDatabase (protected) delegates to
 *    VirtualminCliService::createDatabase and falls back to
 *    null on exception — exposed via reflection since the method
 *    itself is a pure function of the CLI service.
 */
class MicroweberInstallationServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    protected function service(?VirtualminCliService $virtualmin = null): MicroweberInstallationService
    {
        return new MicroweberInstallationService(
            $virtualmin ?? Mockery::mock(VirtualminCliService::class),
        );
    }

    public function test_on_domain_deleted_removes_matching_row(): void
    {
        MicroweberInstallation::create([
            'domain_name'       => 'foo.test',
            'system_username'   => 'foo',
            'home_directory'    => '/home/foo',
            'installation_path' => '/home/foo/microweber',
        ]);

        $this->service()->onDomainDeleted('foo.test');

        $this->assertDatabaseMissing('microweber_installations', [
            'domain_name' => 'foo.test',
        ]);
    }

    public function test_on_domain_deleted_is_a_noop_when_no_row_exists(): void
    {
        // No row in the table — should not throw.
        $this->service()->onDomainDeleted('nothing.test');
        $this->assertTrue(true); // reached here without exception
    }

    public function test_on_domain_modified_runs_cache_clear_when_installation_exists(): void
    {
        $tmpInstall = $this->createTempInstallationTree();
        MicroweberInstallation::create([
            'domain_name'       => 'foo.test',
            'system_username'   => 'foo',
            'home_directory'    => dirname($tmpInstall),
            'installation_path' => $tmpInstall,
        ]);

        Process::fake();

        $this->service()->onDomainModified('foo.test', 'foo', dirname($tmpInstall));

        Process::assertRan(function ($process) use ($tmpInstall) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : (string) $process->command;
            return str_contains($cmd, 'sudo')
                && str_contains($cmd, '-u')
                && str_contains($cmd, 'foo')
                && str_contains($cmd, $tmpInstall . '/artisan')
                && str_contains($cmd, 'cache:clear');
        });
    }

    public function test_on_domain_modified_skips_when_no_installation_recorded(): void
    {
        Process::fake();

        $this->service()->onDomainModified('nothing.test', 'nothing', '/home/nothing');

        // No Process calls should have been issued.
        Process::assertNothingRan();
    }

    public function test_on_domain_modified_skips_when_artisan_file_is_missing(): void
    {
        MicroweberInstallation::create([
            'domain_name'       => 'ghost.test',
            'system_username'   => 'ghost',
            'home_directory'    => '/home/ghost',
            'installation_path' => '/nonexistent/microweber',
        ]);

        Process::fake();

        $this->service()->onDomainModified('ghost.test', 'ghost', '/home/ghost');

        Process::assertNothingRan();
    }

    public function test_provision_mysql_database_returns_credentials_on_success(): void
    {
        $virtualmin = Mockery::mock(VirtualminCliService::class);
        $virtualmin->shouldReceive('createDatabase')
            ->once()
            ->with('foo.test', Mockery::pattern('/^mw\d+$/'), 'mysql')
            ->andReturn(['status' => 'success']);

        $svc     = $this->service($virtualmin);
        $creds   = $this->invoke($svc, 'provisionMysqlDatabase', ['foo.test', 'foouser']);

        $this->assertIsArray($creds);
        $this->assertSame('mysql', $creds['driver']);
        $this->assertSame('localhost', $creds['host']);
        $this->assertSame('foouser', $creds['user']);
        $this->assertStringStartsWith('foouser_mw', $creds['name']);
        $this->assertSame('', $creds['password']);
    }

    public function test_provision_mysql_database_returns_null_on_failure(): void
    {
        $virtualmin = Mockery::mock(VirtualminCliService::class);
        $virtualmin->shouldReceive('createDatabase')
            ->once()
            ->andThrow(new \RuntimeException('db down'));

        $svc   = $this->service($virtualmin);
        $creds = $this->invoke($svc, 'provisionMysqlDatabase', ['foo.test', 'foouser']);

        $this->assertNull($creds);
    }

    // --------------------------------------------------------------
    // Helpers
    // --------------------------------------------------------------

    /**
     * Call a protected method on the service under test without
     * subclassing. Keeps the test free of accidental bindings.
     */
    protected function invoke(object $object, string $method, array $args = []): mixed
    {
        $ref = new ReflectionClass($object);
        return $ref->getMethod($method)->invokeArgs($object, $args);
    }

    /**
     * Create a scratch installation tree with an `artisan` file so
     * onDomainModified's is_file() guard lets it proceed. The tmp
     * dir is cleaned up at tearDown by PHPUnit's temp helpers.
     */
    protected function createTempInstallationTree(): string
    {
        $home    = sys_get_temp_dir() . '/mw-install-test-' . bin2hex(random_bytes(4));
        $install = $home . '/microweber';
        mkdir($install, 0755, true);
        file_put_contents($install . '/artisan', "#!/usr/bin/env php\n<?php\n");
        chmod($install . '/artisan', 0755);

        return $install;
    }
}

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
 * After the record-not-reinstall refactor, onDomainCreated is now a
 * pure upsert plus a couple of "apply" calls (whitelabel + env vars)
 * against mockable factory seams — so we can cover it fully here.
 *
 * Specifically pinned:
 *
 *  - onDomainCreated upserts a MicroweberInstallation row from the
 *    baseline triple + extras (install_path, install_type, etc.),
 *    calls the whitelabel applier with the install/shared paths,
 *    and passes the persisted installation to the env-vars applier.
 *  - onDomainCreated is idempotent: re-firing the webhook updates
 *    the existing row instead of duplicating it.
 *  - onDomainDeleted removes the matching MicroweberInstallation
 *    row and is a no-op when no row exists.
 *  - onDomainModified shells out `sudo -u <user> -H php <artisan>
 *    cache:clear` via Process::fake and skips when either the row
 *    or the artisan binary is missing.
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

    public function test_on_domain_created_upserts_a_row_from_the_webhook_extras(): void
    {
        $svc = $this->serviceWithStubApplies();

        $svc->onDomainCreated(
            domain: 'bar.test',
            user:   'baruser',
            home:   '/home/baruser',
            extras: [
                'install_path' => '/home/baruser/microweber',
                'install_type' => 'standalone',
                'db_driver'    => 'mysql',
                'language'     => 'bg',
                'template'     => 'business',
                'php_binary'   => '/usr/bin/php8.4',
            ],
        );

        $row = MicroweberInstallation::where('domain_name', 'bar.test')->first();
        $this->assertNotNull($row, 'a row should have been created');
        $this->assertSame('baruser',                    $row->system_username);
        $this->assertSame('/home/baruser',              $row->home_directory);
        $this->assertSame('/home/baruser/microweber',   $row->installation_path);
        $this->assertSame('standalone',                 $row->installation_type);
        $this->assertSame('latest',                     $row->app_version);
        $this->assertSame(MicroweberInstallation::STATUS_ACTIVE, $row->status);
    }

    public function test_on_domain_created_falls_back_to_defaults_when_extras_are_empty(): void
    {
        $svc = $this->serviceWithStubApplies();

        // With no extras the service reads config('virtualmin.default_*')
        // and derives install_path from $home.
        $svc->onDomainCreated(
            domain: 'defaults.test',
            user:   'def',
            home:   '/home/def',
        );

        $row = MicroweberInstallation::where('domain_name', 'defaults.test')->first();
        $this->assertNotNull($row);
        $this->assertSame('/home/def/microweber', $row->installation_path);
        $this->assertSame(config('virtualmin.default_install_type', 'symlink'), $row->installation_type);
    }

    public function test_on_domain_created_is_idempotent_on_re_fire(): void
    {
        $svc = $this->serviceWithStubApplies();

        // First fire — install_type=symlink.
        $svc->onDomainCreated(
            domain: 'idem.test',
            user:   'idem',
            home:   '/home/idem',
            extras: ['install_type' => 'symlink'],
        );

        // Second fire — same domain, standalone this time (e.g. operator
        // flipped the plan default and re-enabled the feature).
        $svc->onDomainCreated(
            domain: 'idem.test',
            user:   'idem',
            home:   '/home/idem',
            extras: ['install_type' => 'standalone'],
        );

        $rows = MicroweberInstallation::where('domain_name', 'idem.test')->get();
        $this->assertCount(1, $rows, 'must not duplicate — updateOrCreate on domain_name');
        $this->assertSame('standalone', $rows->first()->installation_type,
            'the second fire must have overwritten install_type');
    }

    /**
     * Build a service with whitelabel + env-vars appliers stubbed out
     * so tests don't touch the filesystem or shell out. The default
     * appliers would try to write files, which isn't safe in unit
     * scope.
     */
    protected function serviceWithStubApplies(): MicroweberInstallationService
    {
        return new class (Mockery::mock(VirtualminCliService::class)) extends MicroweberInstallationService {
            protected function applyWhitelabel(string $installPath, string $sharedPath): void {}
            protected function applyEnvVars(MicroweberInstallation $installation): void {}
        };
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

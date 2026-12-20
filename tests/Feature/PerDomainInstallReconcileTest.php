<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\CreateVirtualminDomainJob;
use App\Models\MicroweberInstallation;
use App\Services\MicroweberInstallationService;
use App\Services\VirtualminCliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PerDomainInstallReconcileTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/mw-scan-one-'.bin2hex(random_bytes(4));
        $this->plant($this->root.'/events', '1.2.3');
        $this->plant($this->root.'/other', '9.9.9');

        // The full scan and a single-domain scan both ask Virtualmin
        // once for the user → FQDN map. These cases cover the
        // filesystem path, so the map is a failed call and the stored
        // label stays put.
        Process::fake([
            '*' => Process::result(output: '{"status":"failure","error":"down"}', exitCode: 0),
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        Mockery::close();
        parent::tearDown();
    }

    public function test_create_domain_job_registers_exactly_one_row(): void
    {
        MicroweberInstallation::create([
            'domain_name' => 'other.test',
            'system_username' => 'other',
            'home_directory' => '/home/other',
            'installation_path' => '/home/other/microweber',
        ]);

        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')->twice()->andReturn(['status' => 'success', 'output' => 'ok']);
        $cli->shouldReceive('generateDkimKey')->twice()->andReturn(['status' => 'success']);
        $cli->shouldReceive('getDomainUser')->twice()->with('events.test')->andReturn('events');
        $cli->shouldReceive('getDomainHome')->twice()->with('events.test')->andReturn('/home/events');
        $this->app->instance(VirtualminCliService::class, $cli);
        $this->app->instance(MicroweberInstallationService::class, new class($cli) extends MicroweberInstallationService
        {
            protected function applyWhitelabel(string $installPath, string $sharedPath): void {}

            protected function applyEnvVars(MicroweberInstallation $installation): void {}
        });

        $job = new CreateVirtualminDomainJob('events.test', 'sekret', [
            'virtualmin-microweber' => true,
        ]);
        $job->handle($cli);
        $job->handle($cli);

        $this->assertSame(2, MicroweberInstallation::query()->count());
        $row = MicroweberInstallation::query()->where('domain_name', 'events.test')->first();
        $this->assertNotNull($row);
        $this->assertSame('events', $row->system_username);
        $this->assertSame('/home/events', $row->home_directory);
        $this->assertSame('/home/events/microweber', $row->installation_path);
        $this->assertSame('other', MicroweberInstallation::query()->where('domain_name', 'other.test')->value('system_username'));
    }

    public function test_failed_create_does_not_register_a_row(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('createDomain')->once()->andReturn(['status' => 'error', 'error' => 'nope']);
        $cli->shouldNotReceive('getDomainUser');
        $cli->shouldNotReceive('getDomainHome');

        $this->expectException(RuntimeException::class);
        try {
            (new CreateVirtualminDomainJob('events.test', 'sekret'))->handle($cli);
        } finally {
            $this->assertSame(0, MicroweberInstallation::query()->count());
        }
    }

    public function test_domain_option_reconciles_only_that_home(): void
    {
        $this->artisan('microweber:scan-installations', [
            '--home-root' => $this->root,
            '--domain' => 'events',
        ])->assertOk();

        $this->assertSame(1, MicroweberInstallation::query()->count());
        $row = MicroweberInstallation::query()->first();
        $this->assertNotNull($row);
        $this->assertSame('events', $row->domain_name);
        $this->assertSame('events', $row->system_username);
        $this->assertSame($this->root.'/events', $row->home_directory);
        $this->assertSame('1.2.3', $row->app_version);
        $this->assertDatabaseMissing('microweber_installations', [
            'system_username' => 'other',
        ]);
    }

    public function test_domain_option_uses_a_stored_home_and_does_not_list_siblings(): void
    {
        MicroweberInstallation::create([
            'domain_name' => 'events.sites.microweber.page',
            'system_username' => 'events',
            'home_directory' => $this->root.'/events',
            'installation_path' => $this->root.'/events/microweber',
            'app_version' => '0.0.1',
        ]);

        $this->artisan('microweber:scan-installations', [
            '--home-root' => $this->root,
            '--domain' => 'events.sites.microweber.page',
        ])->assertOk();

        $this->assertSame(1, MicroweberInstallation::query()->count());
        $row = MicroweberInstallation::query()->first();
        $this->assertNotNull($row);
        $this->assertSame('events.sites.microweber.page', $row->domain_name);
        $this->assertSame('1.2.3', $row->app_version);
        $this->assertDatabaseMissing('microweber_installations', [
            'system_username' => 'other',
        ]);
    }

    public function test_full_scan_still_sees_every_home(): void
    {
        $this->artisan('microweber:scan-installations', [
            '--home-root' => $this->root,
        ])->assertOk();

        $this->assertSame(2, MicroweberInstallation::query()->count());
        $this->assertDatabaseHas('microweber_installations', ['system_username' => 'events']);
        $this->assertDatabaseHas('microweber_installations', ['system_username' => 'other']);
    }

    public function test_domain_option_rejects_a_path_and_writes_nothing(): void
    {
        $this->artisan('microweber:scan-installations', [
            '--home-root' => $this->root,
            '--domain' => '../etc',
        ])->assertFailed();

        $this->assertSame(0, MicroweberInstallation::query()->count());
    }

    private function plant(string $home, string $version): void
    {
        mkdir($home.'/microweber/config', 0777, true);
        file_put_contents($home.'/microweber/config/microweber.php', '<?php return [];');
        file_put_contents($home.'/microweber/version.txt', $version."\n");
    }

    private function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path.'/'.$item;
            if (is_dir($full) && ! is_link($full)) {
                $this->removeTree($full);
            } else {
                unlink($full);
            }
        }
        rmdir($path);
    }
}

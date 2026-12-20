<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Resources\MicroweberInstallations\Pages\ListMicroweberInstallations;
use App\Models\MicroweberInstallation;
use App\Models\User;
use App\Services\MicroweberInstallationService;
use App\Services\VirtualminCliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * Domain column backfill (one list-domains map, not a walk of every
 * Virtualmin user) and the Installations "Create installation" action.
 */
class InstallationDomainAndCreateTest extends TestCase
{
    use RefreshDatabase;

    private ?string $root = null;

    protected function tearDown(): void
    {
        if ($this->root !== null) {
            $this->removeTree($this->root);
            $this->root = null;
        }
        Mockery::close();
        parent::tearDown();
    }

    public function test_scan_rewrites_a_username_to_the_virtualmin_fqdn_and_leaves_other_rows(): void
    {
        $this->root = sys_get_temp_dir().'/mw-scan-'.bin2hex(random_bytes(4));
        $events = $this->plantInstall($this->root, 'events', '2.0.1');
        $this->plantInstall($this->root, 'other', '1.2.3');
        mkdir($this->root.'/emptyuser', 0777, true);

        MicroweberInstallation::create([
            'domain_name' => 'events',
            'system_username' => 'events',
            'home_directory' => $this->root.'/events',
            'installation_path' => $events,
            'status' => MicroweberInstallation::STATUS_ACTIVE,
        ]);
        MicroweberInstallation::create([
            'domain_name' => 'kept.example',
            'system_username' => 'kept',
            'home_directory' => '/home/kept',
            'installation_path' => '/home/kept/microweber',
            'status' => MicroweberInstallation::STATUS_ACTIVE,
        ]);

        $payload = json_encode([
            'status' => 'success',
            'data' => [
                [
                    'name' => 'alias.events.sites.microweber.page',
                    'values' => ['username' => ['events']],
                ],
                [
                    'name' => 'events.sites.microweber.page',
                    'values' => ['username' => ['events']],
                ],
                [
                    'name' => 'other.sites.microweber.page',
                    'values' => ['user' => 'other'],
                ],
            ],
        ]);

        $calls = 0;
        config([
            'virtualmin.cli_path' => 'virtualmin',
            'virtualmin.use_sudo' => 'never',
        ]);
        Process::fake(function ($process) use (&$calls, $payload) {
            $cmd = is_array($process->command)
                ? implode(' ', $process->command)
                : (string) $process->command;
            if (str_contains($cmd, '--user')) {
                throw new \RuntimeException('scan must not call list-domains once per user');
            }
            $calls++;

            return Process::result(output: (string) $payload, exitCode: 0);
        });

        $this->artisan('microweber:scan-installations', [
            '--home-root' => $this->root,
        ])->assertSuccessful();

        $this->assertSame(1, $calls);
        $this->assertSame(3, MicroweberInstallation::query()->count());

        $eventsRow = MicroweberInstallation::query()->where('installation_path', $events)->first();
        $this->assertNotNull($eventsRow);
        $this->assertSame('events.sites.microweber.page', $eventsRow->domain_name);
        $this->assertSame('2.0.1', $eventsRow->app_version);
        $this->assertSame('events', $eventsRow->system_username);

        $this->assertDatabaseHas('microweber_installations', [
            'domain_name' => 'other.sites.microweber.page',
            'system_username' => 'other',
        ]);
        $this->assertDatabaseMissing('microweber_installations', [
            'domain_name' => 'events',
        ]);
        $this->assertDatabaseMissing('microweber_installations', [
            'system_username' => 'emptyuser',
        ]);
        $this->assertDatabaseHas('microweber_installations', [
            'domain_name' => 'kept.example',
            'status' => MicroweberInstallation::STATUS_ACTIVE,
        ]);
    }

    public function test_scan_keeps_the_username_when_virtualmin_has_no_domain_map(): void
    {
        $this->root = sys_get_temp_dir().'/mw-scan-'.bin2hex(random_bytes(4));
        $events = $this->plantInstall($this->root, 'events', '1.0.0');
        MicroweberInstallation::create([
            'domain_name' => 'events',
            'system_username' => 'events',
            'home_directory' => $this->root.'/events',
            'installation_path' => $events,
            'status' => MicroweberInstallation::STATUS_ACTIVE,
        ]);

        config([
            'virtualmin.cli_path' => 'virtualmin',
            'virtualmin.use_sudo' => 'never',
        ]);
        Process::fake([
            '*' => Process::result(output: '{"status":"failure","error":"down"}', exitCode: 0),
        ]);

        $this->artisan('microweber:scan-installations', [
            '--home-root' => $this->root,
        ])->assertSuccessful();

        $this->assertSame(1, MicroweberInstallation::query()->count());
        $this->assertDatabaseHas('microweber_installations', [
            'domain_name' => 'events',
            'installation_path' => $events,
        ]);
    }

    public function test_scan_does_not_replace_a_stored_fqdn(): void
    {
        $this->root = sys_get_temp_dir().'/mw-scan-'.bin2hex(random_bytes(4));
        $events = $this->plantInstall($this->root, 'events', '3.0.0');
        MicroweberInstallation::create([
            'domain_name' => 'events.sites.microweber.page',
            'system_username' => 'events',
            'home_directory' => $this->root.'/events',
            'installation_path' => $events,
            'status' => MicroweberInstallation::STATUS_ACTIVE,
        ]);

        config([
            'virtualmin.cli_path' => 'virtualmin',
            'virtualmin.use_sudo' => 'never',
        ]);
        Process::fake([
            '*' => Process::result(output: json_encode([
                'status' => 'success',
                'data' => [[
                    'name' => 'wrong.example',
                    'values' => ['username' => ['events']],
                ]],
            ]), exitCode: 0),
        ]);

        $this->artisan('microweber:scan-installations', [
            '--home-root' => $this->root,
        ])->assertSuccessful();

        $this->assertSame(1, MicroweberInstallation::query()->count());
        $this->assertDatabaseHas('microweber_installations', [
            'domain_name' => 'events.sites.microweber.page',
            'app_version' => '3.0.0',
        ]);
    }

    public function test_create_installation_registers_exactly_one_row_for_a_known_domain(): void
    {
        $this->actingAs($this->admin());

        MicroweberInstallation::create([
            'domain_name' => 'kept.example',
            'system_username' => 'kept',
            'home_directory' => '/home/kept',
            'installation_path' => '/home/kept/microweber',
            'status' => MicroweberInstallation::STATUS_ACTIVE,
        ]);

        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['events.sites.microweber.page']);
        $cli->shouldReceive('getDomainUser')->andReturn('events');
        $cli->shouldReceive('getDomainHome')->andReturn('/home/events');
        $cli->shouldReceive('enableFeature')
            ->twice()
            ->with('events.sites.microweber.page', 'virtualmin-microweber')
            ->andReturn(['status' => 'success']);
        $this->app->instance(VirtualminCliService::class, $cli);
        $this->app->instance(MicroweberInstallationService::class, new class($cli) extends MicroweberInstallationService
        {
            protected function applyWhitelabel(string $installPath, string $sharedPath): void {}

            protected function applyEnvVars(MicroweberInstallation $installation): void {}
        });

        $page = Livewire::test(ListMicroweberInstallations::class)
            ->assertSee('Create installation')
            ->assertSee('Domain');

        $page->mountAction('create_installation')
            ->set('mountedActions.0.data.domain', 'events.sites.microweber.page')
            ->set('mountedActions.0.data.template', 'ziza')
            ->set('mountedActions.0.data.db_driver', 'mysql')
            ->set('mountedActions.0.data.language', 'bg')
            ->set('mountedActions.0.data.version', '2.1.0')
            ->callMountedAction();

        $page->mountAction('create_installation')
            ->set('mountedActions.0.data.domain', 'events.sites.microweber.page')
            ->set('mountedActions.0.data.template', 'ziza')
            ->set('mountedActions.0.data.db_driver', 'mysql')
            ->set('mountedActions.0.data.language', 'bg')
            ->set('mountedActions.0.data.version', '2.1.0')
            ->callMountedAction();

        $this->assertSame(2, MicroweberInstallation::query()->count());
        $this->assertDatabaseHas('microweber_installations', [
            'domain_name' => 'events.sites.microweber.page',
            'system_username' => 'events',
            'home_directory' => '/home/events',
            'installation_path' => '/home/events/microweber',
            'template' => 'ziza',
            'db_engine' => 'mysql',
            'app_version' => '2.1.0',
            'status' => MicroweberInstallation::STATUS_ACTIVE,
        ]);
        $this->assertDatabaseHas('microweber_installations', [
            'domain_name' => 'kept.example',
        ]);

        $created = MicroweberInstallation::query()
            ->where('domain_name', 'events.sites.microweber.page')
            ->firstOrFail();
        $kept = MicroweberInstallation::query()
            ->where('domain_name', 'kept.example')
            ->firstOrFail();

        $page->assertCanSeeTableRecords([$created, $kept])
            ->searchTable('events.sites')
            ->assertCanSeeTableRecords([$created])
            ->assertCanNotSeeTableRecords([$kept])
            ->sortTable('domain_name', 'asc');
    }

    public function test_create_installation_rejects_a_domain_virtualmin_does_not_know(): void
    {
        $this->actingAs($this->admin());

        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['events.sites.microweber.page']);
        $cli->shouldReceive('getDomainUser')->never();
        $cli->shouldReceive('getDomainHome')->never();
        $cli->shouldReceive('enableFeature')->never();
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(ListMicroweberInstallations::class)
            ->mountAction('create_installation')
            ->set('mountedActions.0.data.domain', 'not-real.test')
            ->set('mountedActions.0.data.db_driver', 'sqlite')
            ->set('mountedActions.0.data.language', 'en')
            ->callMountedAction();

        $this->assertSame(0, MicroweberInstallation::query()->count());
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'admin',
            'email' => 'admin+'.bin2hex(random_bytes(6)).'@test',
            'password' => bcrypt('secret'),
        ]);
    }

    private function plantInstall(string $homeRoot, string $user, string $version): string
    {
        $install = $homeRoot.'/'.$user.'/microweber';
        mkdir($install.'/config', 0777, true);
        file_put_contents($install.'/config/microweber.php', "<?php\nreturn [];\n");
        file_put_contents($install.'/version.txt', $version."\n");

        return $install;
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
            if (is_dir($full)) {
                $this->removeTree($full);
            } else {
                unlink($full);
            }
        }
        rmdir($path);
    }
}

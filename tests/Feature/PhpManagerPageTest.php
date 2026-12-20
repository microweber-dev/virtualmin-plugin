<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Clusters\Microweber\Pages\PhpManager;
use App\Services\VirtualminCliService;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class PhpManagerPageTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();

        parent::tearDown();
    }

    public function test_php_manager_route_is_registered(): void
    {
        $this->assertTrue(
            Route::has('filament.admin.pages.php-manager'),
            'The PhpManager page route must stay registered for operators to access /admin/php-manager.',
        );
    }

    public function test_mount_reads_the_current_domain_php_state(): void
    {
        $this->bindPhpManagerCliMock();

        Livewire::test(PhpManager::class)
            ->assertSet('domains', ['mw1.test', 'mw2.test'])
            ->assertSet('availableVersions', ['8.1', '8.4'])
            ->assertSet('selectedDomain', 'mw1.test')
            ->assertSet('currentVersion', '8.4')
            ->assertSet('currentMode', 'fcgid')
            ->assertSet('currentIni', "memory_limit = 256M\nupload_max_filesize = 64M")
            ->assertSee('Select a domain to manage its PHP version, mode and php.ini.')
            ->assertSee('Current PHP for')
            ->assertSee('mw1.test')
            ->assertSee('8.4')
            ->assertSee('fcgid')
            ->assertSee('memory_limit = 256M');
    }

    public function test_empty_domain_list_shows_the_instruction_and_hides_apply(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->once()->andReturn([]);
        $cli->shouldReceive('listAvailablePhpVersions')->once()->andReturn(['8.4']);
        $cli->shouldReceive('getPhpVersion')->never();
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(PhpManager::class)
            ->assertSet('selectedDomain', null)
            ->assertSee('Select a domain to manage its PHP version, mode and php.ini.')
            ->assertSee('Virtualmin did not return any domains yet.')
            ->assertDontSee('Apply PHP version');
    }

    public function test_apply_version_sends_only_the_selected_domain(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['mw1.test', 'mw2.test']);
        $cli->shouldReceive('listAvailablePhpVersions')->andReturn(['8.1', '8.4']);
        $cli->shouldReceive('getPhpVersion')->andReturn('8.4');
        $cli->shouldReceive('getDomain')->andReturn(['values' => ['php_execution_mode' => 'fcgid']]);
        $cli->shouldReceive('listPhpIni')->andReturn([
            'memory_limit' => '256M',
            'upload_max_filesize' => '64M',
        ]);
        $cli->shouldReceive('setPhpVersion')
            ->once()
            ->with('mw1.test', '8.1')
            ->andReturn(['status' => 'success']);
        $cli->shouldReceive('setPhpMode')->never();
        $cli->shouldReceive('setPhpIni')->never();
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(PhpManager::class)
            ->set('data.php_version', '8.1')
            ->assertActionVisible('apply_version')
            ->callAction('apply_version')
            ->assertSet('selectedDomain', 'mw1.test');
    }

    public function test_apply_mode_sends_only_the_selected_domain(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['mw1.test']);
        $cli->shouldReceive('listAvailablePhpVersions')->andReturn(['8.4']);
        $cli->shouldReceive('getPhpVersion')->andReturn('8.4');
        $cli->shouldReceive('getDomain')->andReturn(['values' => ['php_execution_mode' => 'fcgid']]);
        $cli->shouldReceive('listPhpIni')->andReturn(['memory_limit' => '256M']);
        $cli->shouldReceive('setPhpMode')
            ->once()
            ->with('mw1.test', 'fpm')
            ->andReturn(['status' => 'success']);
        $cli->shouldReceive('setPhpVersion')->never();
        $cli->shouldReceive('setPhpIni')->never();
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(PhpManager::class)
            ->set('data.php_mode', 'fpm')
            ->assertActionVisible('apply_mode')
            ->callAction('apply_mode')
            ->assertSet('selectedDomain', 'mw1.test');
    }

    public function test_apply_ini_sends_parsed_directives_for_the_selected_domain(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['mw1.test']);
        $cli->shouldReceive('listAvailablePhpVersions')->andReturn(['8.4']);
        $cli->shouldReceive('getPhpVersion')->andReturn('8.4');
        $cli->shouldReceive('getDomain')->andReturn(['values' => ['php_execution_mode' => 'fcgid']]);
        $cli->shouldReceive('listPhpIni')->andReturn(['memory_limit' => '256M']);
        $cli->shouldReceive('setPhpIni')
            ->once()
            ->with('mw1.test', ['memory_limit' => '128M'])
            ->andReturn(['status' => 'success']);
        $cli->shouldReceive('setPhpVersion')->never();
        $cli->shouldReceive('setPhpMode')->never();
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(PhpManager::class)
            ->set('data.php_ini', "memory_limit = 128M\n# ignored")
            ->assertActionVisible('apply_ini')
            ->callAction('apply_ini')
            ->assertSet('selectedDomain', 'mw1.test');
    }

    private function bindPhpManagerCliMock(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')
            ->once()
            ->andReturn(['mw1.test', 'mw2.test']);
        $cli->shouldReceive('listAvailablePhpVersions')
            ->once()
            ->andReturn(['8.1', '8.4']);
        $cli->shouldReceive('getPhpVersion')
            ->once()
            ->with('mw1.test')
            ->andReturn('8.4');
        $cli->shouldReceive('getDomain')
            ->once()
            ->with('mw1.test')
            ->andReturn(['values' => ['php_execution_mode' => 'fcgid']]);
        $cli->shouldReceive('listPhpIni')
            ->once()
            ->with('mw1.test', PhpManager::COMMON_INI_DIRECTIVES)
            ->andReturn([
                'memory_limit' => '256M',
                'upload_max_filesize' => '64M',
            ]);
        $this->app->instance(VirtualminCliService::class, $cli);
    }
}

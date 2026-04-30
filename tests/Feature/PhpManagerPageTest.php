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
            ->assertSet('currentIni', "memory_limit = 256M\nupload_max_filesize = 64M");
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

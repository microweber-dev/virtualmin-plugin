<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Clusters\Microweber\Pages\Domains;
use App\Models\User;
use App\Services\VirtualminCliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class PanelDesignTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_domain_actions_are_compiled_icon_buttons(): void
    {
        $blade = file_get_contents(resource_path('views/filament/clusters/microweber/pages/domains.blade.php'));

        $this->assertIsString($blade);
        $this->assertStringContainsString('bg-[#0d6efd]', $blade);
        $this->assertStringContainsString('flex-nowrap', $blade);
        $this->assertStringNotContainsString('style=', $blade);
        $this->assertStringNotContainsString('class="mw-', $blade);

        $admin = User::factory()->create();
        $this->actingAs($admin);

        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['a.test']);
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(Domains::class)
            ->assertSeeHtml('flex-nowrap')
            ->assertSeeHtml('aria-label="Change a.test"')
            ->assertSeeHtml('aria-label="Delete a.test"')
            ->assertSeeHtml('bg-[#0d6efd]')
            ->assertDontSeeHtml('class="mw-');
    }

    public function test_installation_row_actions_use_one_menu(): void
    {
        $source = file_get_contents(app_path('Filament/Resources/MicroweberInstallations/Pages/ListMicroweberInstallations.php'));

        $this->assertIsString($source);
        $this->assertStringContainsString('ActionGroup::make', $source);
        $this->assertStringContainsString("->label('Actions')", $source);
        $this->assertStringContainsString('heroicon-m-ellipsis-vertical', $source);
    }

    public function test_custom_pages_use_utilities_instead_of_dead_mw_classes(): void
    {
        $files = [
            'domains.blade.php',
            'email-accounts.blade.php',
            'modules.blade.php',
            'php-manager.blade.php',
            'file-browser.blade.php',
            'versions.blade.php',
        ];

        foreach ($files as $file) {
            $blade = file_get_contents(resource_path('views/filament/clusters/microweber/pages/'.$file));
            $this->assertIsString($blade, $file);
            $this->assertStringNotContainsString('class="mw-', $blade, $file);
            $this->assertStringNotContainsString('style=', $blade, $file);
            $this->assertStringContainsString('dark:', $blade, $file);
        }

        $templates = file_get_contents(resource_path('views/filament/clusters/microweber/pages/templates.blade.php'));
        $this->assertIsString($templates);
        $this->assertStringContainsString('max-h-[32rem]', $templates);
        $this->assertStringContainsString('h-[108px]', $templates);
        $this->assertStringContainsString('w-[180px]', $templates);
        $this->assertStringContainsString('max-h-[108px]', $templates);
        $this->assertStringContainsString('object-cover', $templates);
        $this->assertStringContainsString('rounded-lg', $templates);
        $this->assertStringContainsString('bg-white', $templates);
        $this->assertStringNotContainsString('<style', $templates);
        $this->assertStringNotContainsString('style=', $templates);
        $this->assertStringNotContainsString('class="mw-', $templates);
    }
}

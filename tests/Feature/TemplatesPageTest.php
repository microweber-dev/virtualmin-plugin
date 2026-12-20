<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Clusters\Microweber\Pages\Templates;
use App\Jobs\UpdateTemplates;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

class TemplatesPageTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/mw-templates-page-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/Templates/Simple', 0777, true);
        file_put_contents($this->root.'/Templates/Simple/composer.json', '{"version":"3.1.0"}');
        config(['virtualmin.shared_mw_path' => $this->root]);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function test_templates_route_requires_the_panel_login(): void
    {
        $this->assertTrue(Route::has('filament.admin.pages.templates'));
        $this->get('/admin/templates')->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_page_lists_templates_from_the_faked_shared_tree(): void
    {
        $this->actingAs($this->admin());

        Livewire::test(Templates::class)
            ->assertSet('rows.0.name', 'Simple')
            ->assertSet('rows.0.version', '3.1.0')
            ->assertSee('Simple');
    }

    public function test_preview_cell_is_a_fixed_thumbnail(): void
    {
        file_put_contents($this->root.'/Templates/Simple/screenshot.jpg', 'jpeg-bytes');
        $this->actingAs($this->admin());

        Livewire::test(Templates::class)
            ->assertSeeHtml('h-[108px]')
            ->assertSeeHtml('w-[180px]')
            ->assertSeeHtml('max-h-[108px]')
            ->assertSeeHtml('object-cover')
            ->assertSeeHtml('object-top')
            ->assertSeeHtml('overflow-hidden')
            ->assertDontSeeHtml('<style')
            ->assertDontSeeHtml('mw-template-thumb');
    }

    public function test_update_action_dispatches_the_existing_templates_job(): void
    {
        $this->actingAs($this->admin());
        Queue::fake();

        Livewire::test(Templates::class)
            ->mountAction('update_templates')
            ->callMountedAction();

        Queue::assertPushed(UpdateTemplates::class);
    }

    public function test_thumbnail_route_is_limited_to_authenticated_users(): void
    {
        file_put_contents($this->root.'/Templates/Simple/screenshot.jpg', 'jpeg-bytes');

        $this->get('/shared-preview/template/Simple')->assertForbidden();

        $this->actingAs($this->admin())
            ->get('/shared-preview/template/Simple')
            ->assertOk();

        $this->actingAs($this->admin())
            ->get('/shared-preview/template/'.rawurlencode('..'))
            ->assertNotFound();
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'admin',
            'email' => 'admin+'.bin2hex(random_bytes(4)).'@test',
            'password' => bcrypt('secret'),
        ]);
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

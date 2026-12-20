<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Clusters\Microweber\Pages\Modules;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

class ModulesPageTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().'/mw-modules-page-'.bin2hex(random_bytes(4));
        mkdir($this->root.'/Modules/Accordion', 0777, true);
        file_put_contents($this->root.'/Modules/Accordion/module.json', json_encode([
            'name' => 'Accordion',
            'alias' => 'accordion',
            'description' => 'Folding panels',
        ]));
        config([
            'virtualmin.shared_mw_path' => $this->root,
            'virtualmin.modules_path' => '',
        ]);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function test_modules_route_requires_the_panel_login(): void
    {
        $this->assertTrue(Route::has('filament.admin.pages.modules'));
        $this->get('/admin/modules')->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_page_lists_modules_from_the_faked_shared_tree(): void
    {
        $this->actingAs(User::create([
            'name' => 'admin',
            'email' => 'admin+'.bin2hex(random_bytes(4)).'@test',
            'password' => bcrypt('secret'),
        ]));

        Livewire::test(Modules::class)
            ->assertSet('rows.0.name', 'Accordion')
            ->assertSet('rows.0.alias', 'accordion')
            ->assertSee('Folding panels');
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

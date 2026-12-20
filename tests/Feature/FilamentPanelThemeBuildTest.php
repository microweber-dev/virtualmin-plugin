<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Runs only after `npm run build`. Proves the panel HTML points at the
 * compiled theme (not merely that the path is registered) and that a
 * utility from the Templates page is in that CSS.
 */
class FilamentPanelThemeBuildTest extends TestCase
{
    use RefreshDatabase;

    protected function shouldFakeVite(): bool
    {
        return false;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! is_file(public_path('build/manifest.json'))) {
            $this->markTestSkipped('public/build is produced by npm run build and is not committed.');
        }
    }

    public function test_panel_loads_the_built_theme_and_the_sample_utility_is_compiled(): void
    {
        $manifest = json_decode((string) file_get_contents(public_path('build/manifest.json')), true);
        $this->assertIsArray($manifest);
        $this->assertArrayHasKey('resources/css/filament/admin/theme.css', $manifest);

        $relative = $manifest['resources/css/filament/admin/theme.css']['file'] ?? null;
        $this->assertIsString($relative);

        $cssPath = public_path('build/'.$relative);
        $this->assertFileExists($cssPath);
        $css = (string) file_get_contents($cssPath);

        $this->assertMatchesRegularExpression('/max-height:\s*32rem/', $css);
        $this->assertStringContainsString('.rounded-lg', $css);
        $this->assertStringContainsString('.bg-white', $css);
        $this->assertStringContainsString('.overflow-x-auto', $css);

        $root = sys_get_temp_dir().'/mw-theme-build-'.bin2hex(random_bytes(4));
        mkdir($root.'/Templates/Simple', 0777, true);
        file_put_contents($root.'/Templates/Simple/composer.json', '{"version":"1.0.0"}');
        config(['virtualmin.shared_mw_path' => $root]);

        try {
            $user = User::factory()->create();

            $this->actingAs($user)
                ->get('/admin')
                ->assertSuccessful()
                ->assertSee($relative, false);

            $this->actingAs($user)
                ->get('/admin/templates')
                ->assertSuccessful()
                ->assertSee($relative, false)
                ->assertSee('max-h-[32rem]', false);
        } finally {
            $this->removeTree($root);
        }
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

<?php

declare(strict_types=1);

namespace Tests\Feature;

use Filament\Facades\Filament;
use Tests\TestCase;

/**
 * The admin panel compiles its own Tailwind theme. Filament's stock
 * CSS is built with source(none), so utility classes in the custom
 * pages only exist when this theme is registered and built.
 */
class FilamentPanelThemeTest extends TestCase
{
    public function test_admin_panel_registers_the_vite_theme(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertNotNull($panel);
        $this->assertSame(
            'resources/css/filament/admin/theme.css',
            $panel->getViteTheme(),
        );
    }

    public function test_theme_css_imports_filament_and_scans_app_views(): void
    {
        $css = file_get_contents(base_path('resources/css/filament/admin/theme.css'));

        $this->assertIsString($css);
        $this->assertStringContainsString(
            'vendor/filament/filament/resources/css/theme.css',
            $css,
        );
        $this->assertStringContainsString("@source '../../../../app/Filament/**/*';", $css);
        $this->assertStringContainsString("@source '../../../../resources/views/**/*.blade.php';", $css);
        $this->assertStringContainsString("@source '../../../../resources/views/filament/**/*';", $css);
    }

    public function test_vite_config_builds_the_panel_theme(): void
    {
        $config = file_get_contents(base_path('vite.config.js'));

        $this->assertIsString($config);
        $this->assertStringContainsString('resources/css/filament/admin/theme.css', $config);
    }

    public function test_templates_page_uses_a_utility_the_theme_must_emit(): void
    {
        $blade = file_get_contents(resource_path('views/filament/clusters/microweber/pages/templates.blade.php'));

        $this->assertIsString($blade);
        $this->assertStringContainsString('max-h-[32rem]', $blade);
        $this->assertStringContainsString('rounded-lg', $blade);
        $this->assertStringContainsString('bg-white', $blade);
    }

    public function test_installer_builds_the_theme_on_install_and_update(): void
    {
        $script = file_get_contents(base_path('scripts/install-microweber-manager.sh'));
        $plugin = file_get_contents(base_path('scripts/install.sh'));
        $docs = file_get_contents(base_path('docs/INSTALLATION.md'));

        $this->assertIsString($script);
        $this->assertIsString($plugin);
        $this->assertIsString($docs);
        $this->assertStringContainsString('npm ci --include=dev', $script);
        $this->assertStringContainsString('npm run build', $script);
        $this->assertStringContainsString('install-microweber-manager.sh', $plugin);
        $this->assertStringContainsString('npm ci --include=dev && npm run build', $plugin);
        $this->assertStringContainsString('npm ci --include=dev && npm run build', $docs);
    }

    public function test_node_modules_and_the_vite_build_are_gitignored(): void
    {
        $ignore = file_get_contents(base_path('.gitignore'));

        $this->assertIsString($ignore);
        $this->assertMatchesRegularExpression('/^\/node_modules$/m', $ignore);
        $this->assertMatchesRegularExpression('/^\/public\/build$/m', $ignore);
    }
}

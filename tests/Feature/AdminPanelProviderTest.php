<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use Filament\Facades\Filament;
use Filament\Support\Colors\Color;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Regression guard for the Filament admin panel.
 *
 * Phase 13 added `App\Providers\Filament\AdminPanelProvider` because
 * `/admin` was 404'ing in production — Filament discovers panels
 * through registered service providers and the Laravel skeleton
 * shipped without one. There is nothing structural stopping someone
 * from removing the provider again during a refactor; that would
 * silently break the dashboard, `make:filament-user`, AND every
 * Filament Resource we've shipped.
 *
 * This test asserts:
 *   1. AdminPanelProvider is registered in bootstrap/providers.php
 *   2. The Filament login route is registered
 *   3. The MicroweberInstallations resource list route is registered
 *   4. The Webhook log resource list route is registered
 *   5. An unauthenticated GET /admin redirects to the Filament
 *      login page (not 404 — the panel is mounted)
 *   6. An authenticated GET /admin returns 200 (Filament dashboard)
 */
class AdminPanelProviderTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_panel_provider_is_registered_in_bootstrap_providers(): void
    {
        $providers = require base_path('bootstrap/providers.php');

        $this->assertIsArray($providers);
        $this->assertContains(
            AdminPanelProvider::class,
            $providers,
            'AdminPanelProvider must be in bootstrap/providers.php — without it /admin returns 404'
        );
    }

    public function test_filament_login_route_is_registered(): void
    {
        $this->assertTrue(
            Route::has('filament.admin.auth.login'),
            'filament.admin.auth.login must resolve — needed by `make:filament-user` and the Filament login redirect'
        );
    }

    public function test_filament_profile_route_is_registered(): void
    {
        $this->assertTrue(
            Route::has('filament.admin.auth.profile'),
            'filament.admin.auth.profile must resolve so operators can manage optional 2FA from the built-in profile page'
        );
    }

    public function test_admin_panel_exposes_optional_app_authentication(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertNotNull($panel);
        $this->assertTrue($panel->hasProfile(), 'The admin panel must expose a profile page so operators can enable or disable 2FA.');
        $this->assertTrue($panel->hasMultiFactorAuthentication(), 'The admin panel must register Filament multi-factor providers.');
        $this->assertFalse($panel->isMultiFactorAuthenticationRequired(), '2FA must remain optional for this dashboard.');
        $this->assertArrayHasKey('app', $panel->getMultiFactorAuthenticationProviders());
    }

    public function test_microweber_installations_resource_route_is_registered(): void
    {
        $this->assertTrue(
            Route::has('filament.admin.resources.microweber-installations.index'),
            'MicroweberInstallationResource list route must be registered — operators reach Installations through it'
        );
    }

    public function test_virtualmin_webhook_log_resource_route_is_registered(): void
    {
        $this->assertTrue(
            Route::has('filament.admin.resources.virtualmin-webhook-logs.index'),
            'VirtualminWebhookLogResource list route must be registered — operators triage webhook failures through it'
        );
    }

    public function test_admin_root_redirects_unauthenticated_visitors_to_login(): void
    {
        // Filament default behaviour: /admin requires auth, redirects
        // unauthenticated users to /admin/login. The important thing
        // here is that we get a redirect (not a 404).
        $response = $this->get('/admin');

        $response->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_authenticated_user_can_load_the_admin_dashboard(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/admin')
            ->assertSuccessful();   // Filament Dashboard page
    }

    public function test_panel_uses_the_microweber_brand(): void
    {
        $panel = Filament::getPanel('admin');

        $this->assertSame('Microweber Manager', $panel->getBrandName());
        $this->assertNotNull($panel->getBrandLogo());
        $this->assertNotNull($panel->getDarkModeBrandLogo());
        $this->assertNotNull($panel->getFavicon());
        $this->assertSame(Color::hex('#0d6efd'), $panel->getColors()['primary']);
        $this->assertFileExists(public_path('favicon.ico'));
        $this->assertFileExists(public_path('favicon.png'));
        $this->assertFileExists(public_path('images/microweber-logo.svg'));
        $this->assertGreaterThan(100, filesize(public_path('favicon.ico')));
    }

    public function test_authenticated_user_can_load_the_filament_profile_page(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/admin/profile')
            ->assertSuccessful();
    }
}

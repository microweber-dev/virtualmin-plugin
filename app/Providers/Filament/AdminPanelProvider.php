<?php

declare(strict_types=1);

namespace App\Providers\Filament;

use App\Filament\Auth\Login;
use App\Filament\Widgets\ServerStatusWidget;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * The dashboard's only Filament panel — mounted at /admin and
 * authenticated via Filament's stock guard. The panel's content
 * tree is built up by the App\Filament\Clusters\Microweber\*
 * pages and resources via Filament's auto-discovery.
 *
 * Without this provider /admin returns 404 and
 * `php artisan make:filament-user` aborts because there's no
 * panel to enrol the user against.
 */
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('admin')
            ->path('admin')
            // Stock Filament CSS is Tailwind source(none). This Vite build
            // is what emits utility classes used by the custom pages.
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->default()
            ->login(Login::class)
            ->profile()
            ->multiFactorAuthentication([
                AppAuthentication::make()
                    ->brandName('Microweber Manager')
                    ->recoverable(),
            ], isRequired: false)
            ->brandName('Microweber Manager')
            ->brandLogo(fn (): string => asset('images/microweber-logo.svg'))
            ->darkModeBrandLogo(fn (): string => asset('images/microweber-logo-dark.svg'))
            ->brandLogoHeight('2rem')
            ->favicon(fn (): string => asset('favicon.ico'))
            ->colors([
                'primary' => Color::hex('#0d6efd'),
            ])
            ->renderHook(
                PanelsRenderHook::STYLES_AFTER,
                fn (): string => view('filament.hooks.admin-polish')->render(),
            )
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\\Filament\\Clusters')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                ServerStatusWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}

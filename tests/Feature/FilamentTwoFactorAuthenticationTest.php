<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class FilamentTwoFactorAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    public function test_password_only_login_still_works_for_users_without_two_factor_enabled(): void
    {
        $user = User::factory()->create([
            'password' => bcrypt('secret-pass'),
        ]);

        Livewire::test(Login::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'secret-pass')
            ->set('data.remember', false)
            ->call('authenticate');

        $this->assertAuthenticatedAs($user);
    }

    public function test_login_requires_and_accepts_a_totp_code_when_two_factor_is_enabled(): void
    {
        $provider = AppAuthentication::make();

        $user = User::factory()->create([
            'password' => bcrypt('secret-pass'),
        ]);

        $secret = $provider->generateSecret();
        $user->saveAppAuthenticationSecret($secret);
        $user->saveAppAuthenticationRecoveryCodes($provider->generateRecoveryCodes());

        $component = Livewire::test(Login::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'secret-pass')
            ->set('data.remember', false)
            ->call('authenticate')
            ->assertSet('userUndertakingMultiFactorAuthentication', fn (?string $value): bool => filled($value));

        $this->assertGuest();

        $component
            ->set('data.multiFactor.app.code', $provider->getCurrentCode($user, $secret))
            ->call('authenticate');

        $this->assertAuthenticatedAs($user);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DashboardLoginToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardLoginTokenTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_token_logs_the_user_into_the_admin_panel(): void
    {
        $user = User::factory()->create();
        $plainToken = str_repeat('a', 64);

        $token = DashboardLoginToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->addMinute(),
        ]);

        $this->get(route('users.login-with-token', ['user' => $user->id, 'token' => $plainToken]))
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($token->fresh()?->used_at);
    }

    public function test_invalid_token_redirects_to_admin_login_without_authenticating(): void
    {
        $user = User::factory()->create();

        $this->get(route('users.login-with-token', ['user' => $user->id, 'token' => 'missing']))
            ->assertRedirect(route('filament.admin.auth.login'));

        $this->assertGuest();
    }

    public function test_expired_token_redirects_to_admin_login_without_authenticating(): void
    {
        $user = User::factory()->create();
        $plainToken = str_repeat('b', 64);

        DashboardLoginToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->subSecond(),
        ]);

        $this->get(route('users.login-with-token', ['user' => $user->id, 'token' => $plainToken]))
            ->assertRedirect(route('filament.admin.auth.login'));

        $this->assertGuest();
    }

    public function test_used_token_cannot_be_reused(): void
    {
        $user = User::factory()->create();
        $plainToken = str_repeat('c', 64);

        DashboardLoginToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plainToken),
            'expires_at' => now()->addMinute(),
            'used_at' => now(),
        ]);

        $this->get(route('users.login-with-token', ['user' => $user->id, 'token' => $plainToken]))
            ->assertRedirect(route('filament.admin.auth.login'));

        $this->assertGuest();
    }
}

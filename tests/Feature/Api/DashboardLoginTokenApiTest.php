<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ApiKey;
use App\Models\DashboardLoginToken;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardLoginTokenApiTest extends TestCase
{
    use RefreshDatabase;

    protected array $authHeaders;

    protected function setUp(): void
    {
        parent::setUp();

        ApiKey::create(['name' => 'test', 'api_key' => 'k', 'api_secret' => 's']);
        $this->authHeaders = ['X-Api-Key' => 'k', 'X-Api-Secret' => 's'];
    }

    public function test_generate_login_token_returns_token_and_login_url(): void
    {
        $user = User::factory()->create();

        $response = $this->withHeaders($this->authHeaders)
            ->getJson(route('api.users.generate-login-token', ['user' => $user->id]));

        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('message', 'Login token generated');

        $token = (string) $response->json('data.token');

        $this->assertSame(64, strlen($token));
        $this->assertSame(
            route('users.login-with-token', ['user' => $user->id, 'token' => $token]),
            $response->json('data.login_url'),
        );

        $this->assertDatabaseHas('dashboard_login_tokens', [
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $token),
        ]);
    }

    public function test_generate_login_token_replaces_previous_tokens_for_the_user(): void
    {
        $user = User::factory()->create();

        DashboardLoginToken::create([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'old-token'),
            'expires_at' => now()->addMinute(),
        ]);

        $response = $this->withHeaders($this->authHeaders)
            ->postJson(route('api.users.generate-login-token', ['user' => $user->id]));

        $response->assertOk();

        $this->assertDatabaseCount('dashboard_login_tokens', 1);
        $this->assertDatabaseMissing('dashboard_login_tokens', [
            'user_id' => $user->id,
            'token_hash' => hash('sha256', 'old-token'),
        ]);
    }
}

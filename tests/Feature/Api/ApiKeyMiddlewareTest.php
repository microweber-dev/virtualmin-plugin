<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ApiKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pins the auth contract ported from PhyrePanel's ApiKeyMiddleware:
 *   - Missing / wrong / partial credentials → 401 {"error": "Unauthorized"}
 *   - Valid pair → request proceeds (health-protected stand-in: the
 *     installations index route.)
 *   - enable_whitelisted_ips=true blocks requests from other IPs.
 */
class ApiKeyMiddlewareTest extends TestCase
{
    use RefreshDatabase;

    public function test_missing_headers_return_401(): void
    {
        $this->getJson(route('api.installations.index'))
            ->assertStatus(401)
            ->assertExactJson(['error' => 'Unauthorized']);
    }

    public function test_wrong_credentials_return_401(): void
    {
        ApiKey::create([
            'name' => 'valid', 'api_key' => 'real-key', 'api_secret' => 'real-secret',
        ]);

        $this->withHeaders(['X-Api-Key' => 'real-key', 'X-Api-Secret' => 'WRONG'])
            ->getJson(route('api.installations.index'))
            ->assertStatus(401);
    }

    public function test_valid_pair_passes_the_gate(): void
    {
        $key = ApiKey::create([
            'name' => 'valid', 'api_key' => 'real-key', 'api_secret' => 'real-secret',
        ]);

        $resp = $this->withHeaders(['X-Api-Key' => 'real-key', 'X-Api-Secret' => 'real-secret'])
            ->getJson(route('api.installations.index'));

        $resp->assertOk()->assertJsonPath('status', 'ok');

        $this->assertNotNull($key->fresh()->last_used_at,
            'Middleware must stamp last_used_at on successful auth.');
    }

    public function test_ip_allowlist_blocks_unknown_sources(): void
    {
        ApiKey::create([
            'name' => 'strict', 'api_key' => 'k', 'api_secret' => 's',
            'enable_whitelisted_ips' => true,
            'whitelisted_ips'        => '203.0.113.10, 203.0.113.11',
        ]);

        // TestCase::getJson uses 127.0.0.1 by default — not in the list.
        $this->withHeaders(['X-Api-Key' => 'k', 'X-Api-Secret' => 's'])
            ->getJson(route('api.installations.index'))
            ->assertStatus(401);
    }

    public function test_ip_allowlist_accepts_listed_sources(): void
    {
        ApiKey::create([
            'name' => 'strict', 'api_key' => 'k', 'api_secret' => 's',
            'enable_whitelisted_ips' => true,
            'whitelisted_ips'        => '127.0.0.1',
        ]);

        $this->withHeaders(['X-Api-Key' => 'k', 'X-Api-Secret' => 's'])
            ->getJson(route('api.installations.index'))
            ->assertOk();
    }
}

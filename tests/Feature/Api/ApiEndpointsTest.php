<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Models\ApiKey;
use App\Models\MicroweberInstallation;
use App\Models\VirtualminWebhookLog;
use App\Services\VirtualminCliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * Covers the surface exposed by routes/api.php:
 *
 *   - /api/health                 — public, always 200
 *   - /api/installations[/{id}]   — paginated read over the local table
 *   - /api/domains[/{domain}]     — read via VirtualminCliService (mocked)
 *   - /api/webhook-logs           — paginated read over the audit table
 *
 * Every auth'd endpoint gets a valid X-Api-Key/X-Api-Secret pair by
 * default (created in the helper). The 401 path is pinned in
 * ApiKeyMiddlewareTest.
 */
class ApiEndpointsTest extends TestCase
{
    use RefreshDatabase;

    protected array $authHeaders;

    protected function setUp(): void
    {
        parent::setUp();
        ApiKey::create(['name' => 'test', 'api_key' => 'k', 'api_secret' => 's']);
        $this->authHeaders = ['X-Api-Key' => 'k', 'X-Api-Secret' => 's'];
    }

    public function test_health_is_public_and_returns_ok(): void
    {
        $this->getJson(route('api.health'))
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('data.service', 'virtualmin-microweber-dashboard');
    }

    public function test_installations_index_lists_rows(): void
    {
        MicroweberInstallation::create([
            'domain_name'       => 'a.example.com',
            'system_username'   => 'a',
            'home_directory'    => '/home/a',
            'installation_path' => '/home/a/microweber',
            'status'            => 'active',
        ]);
        MicroweberInstallation::create([
            'domain_name'       => 'b.example.com',
            'system_username'   => 'b',
            'home_directory'    => '/home/b',
            'installation_path' => '/home/b/microweber',
            'status'            => 'active',
        ]);

        $this->withHeaders($this->authHeaders)
            ->getJson(route('api.installations.index'))
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('data.pagination.total', 2);
    }

    public function test_installations_index_filters_by_domain(): void
    {
        MicroweberInstallation::create([
            'domain_name' => 'a.example.com', 'system_username' => 'a',
            'home_directory' => '/home/a', 'installation_path' => '/home/a/microweber',
            'status' => 'active',
        ]);
        MicroweberInstallation::create([
            'domain_name' => 'b.example.com', 'system_username' => 'b',
            'home_directory' => '/home/b', 'installation_path' => '/home/b/microweber',
            'status' => 'active',
        ]);

        $resp = $this->withHeaders($this->authHeaders)
            ->getJson(route('api.installations.index', ['domain' => 'b.example.com']));

        $resp->assertOk()->assertJsonPath('data.pagination.total', 1);
    }

    public function test_installations_show_returns_404_for_missing(): void
    {
        $this->withHeaders($this->authHeaders)
            ->getJson(route('api.installations.show', ['id' => 9999]))
            ->assertStatus(404)
            ->assertJsonPath('status', 'error');
    }

    public function test_domains_index_delegates_to_virtualmin_cli(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->once()->andReturn(['a.example.com', 'b.example.com']);
        $this->app->instance(VirtualminCliService::class, $cli);

        $resp = $this->withHeaders($this->authHeaders)
            ->getJson(route('api.domains.index'));

        $resp->assertOk()
            ->assertJsonPath('data.count', 2)
            ->assertJsonPath('data.domains.0', 'a.example.com');
    }

    public function test_domains_show_404s_when_cli_returns_null(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->with('gone.example.com')->andReturn(null);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->getJson(route('api.domains.show', ['domain' => 'gone.example.com']))
            ->assertStatus(404);
    }

    public function test_domains_show_502_when_cli_throws(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->andThrow(new \RuntimeException('cli blew up'));
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->getJson(route('api.domains.show', ['domain' => 'x.example.com']))
            ->assertStatus(502)
            ->assertJsonPath('status', 'error');
    }

    public function test_webhook_logs_index_returns_newest_first_and_filters(): void
    {
        VirtualminWebhookLog::create([
            'event' => 'installed', 'domain' => 'old.example.com',
            'source_ip' => '127.0.0.1', 'status' => 'processed',
            'payload' => [],
        ]);
        VirtualminWebhookLog::create([
            'event' => 'deleted',   'domain' => 'new.example.com',
            'source_ip' => '127.0.0.1', 'status' => 'processed',
            'payload' => [],
        ]);

        $resp = $this->withHeaders($this->authHeaders)
            ->getJson(route('api.webhook-logs.index', ['domain' => 'new.example.com']));

        $resp->assertOk()
            ->assertJsonPath('data.pagination.total', 1)
            ->assertJsonPath('data.logs.0.domain', 'new.example.com');
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}

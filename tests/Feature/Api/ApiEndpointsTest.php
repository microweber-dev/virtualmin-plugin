<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Jobs\AddVirtualminAliasJob;
use App\Jobs\CreateVirtualminDomainJob;
use App\Models\ApiKey;
use App\Models\MicroweberInstallation;
use App\Models\VirtualminWebhookLog;
use App\Services\VirtualminCliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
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
            'domain_name' => 'a.example.com',
            'system_username' => 'a',
            'home_directory' => '/home/a',
            'installation_path' => '/home/a/microweber',
            'status' => 'active',
        ]);
        MicroweberInstallation::create([
            'domain_name' => 'b.example.com',
            'system_username' => 'b',
            'home_directory' => '/home/b',
            'installation_path' => '/home/b/microweber',
            'status' => 'active',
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

    public function test_domains_store_requires_auth(): void
    {
        $this->postJson(route('api.domains.store'), [
            'domain' => 'unauth.example.com', 'password' => 'Strong123!',
        ])->assertStatus(401);
    }

    public function test_domains_store_validates_required_fields(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.store'), [])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error')
            ->assertJsonStructure(['errors' => ['domain', 'password']]);
    }

    public function test_domains_store_rejects_invalid_domain_format(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.store'), [
                'domain' => 'not a domain', 'password' => 'Strong123!',
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    public function test_domains_store_dispatches_create_job_with_microweber_defaults(): void
    {
        Queue::fake();

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.store'), [
                'domain' => 'new.example.com', 'password' => 'Strong123!',
            ])
            ->assertStatus(202)
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('data.domain', 'new.example.com')
            ->assertJsonPath('data.status', 'accepted');

        Queue::assertPushed(CreateVirtualminDomainJob::class, function ($job) {
            return $job->domain === 'new.example.com'
                && $job->password === 'Strong123!'
                && ($job->extra['virtualmin-microweber'] ?? null) === true
                && ($job->extra['default-features'] ?? null) === true
                && ($job->extra['mail'] ?? null) === true
                && ($job->extra['mysql'] ?? null) === true;
        });
    }

    public function test_domains_store_writes_per_call_override_file(): void
    {
        Queue::fake();
        $path = (string) config('virtualmin.api_override_dir').'/tpl.example.com.txt';
        @unlink($path);

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.store'), [
                'domain' => 'tpl.example.com',
                'password' => 'Strong123!',
                'template' => 'business',
                'language' => 'bg',
                'install_type' => 'standalone',
                'db_driver' => 'mysql',
            ])
            ->assertStatus(202);

        $this->assertFileExists($path);
        $lines = file_get_contents($path);
        $this->assertStringContainsString('template=business', $lines);
        $this->assertStringContainsString('language=bg', $lines);
        $this->assertStringContainsString('install_type=standalone', $lines);
        $this->assertStringContainsString('db_driver=mysql', $lines);

        @unlink($path);
    }

    public function test_domains_store_rejects_invalid_template_slug(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.store'), [
                'domain' => 'bad.example.com', 'password' => 'Strong123!',
                'template' => 'has spaces!',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.template.0', 'The template field format is invalid.');
    }

    public function test_domains_store_rejects_bad_install_type(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.store'), [
                'domain' => 'bad.example.com', 'password' => 'Strong123!',
                'install_type' => 'bogus',
            ])
            ->assertStatus(422);
    }

    public function test_domains_store_honours_with_microweber_false_flag(): void
    {
        Queue::fake();

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.store'), [
                'domain' => 'plain.example.com', 'password' => 'Strong123!',
                'with_microweber' => false,
            ])
            ->assertStatus(202);

        Queue::assertPushed(CreateVirtualminDomainJob::class, function ($job) {
            return ! array_key_exists('virtualmin-microweber', $job->extra);
        });
    }

    public function test_domains_destroy_requires_auth(): void
    {
        $this->deleteJson(route('api.domains.destroy', ['domain' => 'x.example.com']))
            ->assertStatus(401);
    }

    public function test_domains_destroy_404s_when_domain_missing(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->with('gone.example.com')->andReturn(null);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->deleteJson(route('api.domains.destroy', ['domain' => 'gone.example.com']))
            ->assertStatus(404);
    }

    public function test_domains_update_modifies_via_cli(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->with('mod.example.com')->andReturn(['domain' => 'mod.example.com']);
        $cli->shouldReceive('modifyDomain')
            ->once()
            ->withArgs(function (string $d, array $changes) {
                return $d === 'mod.example.com'
                    && ($changes['desc'] ?? null) === 'New desc'
                    && ($changes['plan'] ?? null) === 'microweber';
            })
            ->andReturn(['status' => 'success', 'output' => 'modified']);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->patchJson(route('api.domains.update', ['domain' => 'mod.example.com']), [
                'description' => 'New desc',
                'plan' => 'microweber',
            ])
            ->assertOk()
            ->assertJsonPath('data.changed.0', 'desc')
            ->assertJsonPath('data.changed.1', 'plan');
    }

    public function test_domains_update_502_message_falls_back_to_stdout_when_stderr_empty(): void
    {
        // Regression: virtualmin's CLI prints validation errors (e.g.
        // "Description cannot contain the : character") to stdout with
        // an empty stderr. Older code used $err ?? $out which doesn't
        // fall through on empty-string, so the operator saw a blank
        // 502 message. The fix coalesces on emptiness, not null-ness.
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->andReturn(['domain' => 'mod.example.com']);
        $cli->shouldReceive('modifyDomain')->once()->andReturn([
            'status' => 'error',
            'error' => '',
            'output' => 'Description cannot contain the : character',
            'exit_code' => 1,
        ]);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->patchJson(route('api.domains.update', ['domain' => 'mod.example.com']), [
                'description' => 'has: a colon',
            ])
            ->assertStatus(502)
            ->assertJsonPath('message', 'Domain modify failed: Description cannot contain the : character');
    }

    public function test_domains_update_400s_when_no_changes(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->andReturn(['domain' => 'mod.example.com']);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->patchJson(route('api.domains.update', ['domain' => 'mod.example.com']), [])
            ->assertStatus(400);
    }

    public function test_domains_update_404_when_missing(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->andReturn(null);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->patchJson(route('api.domains.update', ['domain' => 'gone.example.com']), ['description' => 'x'])
            ->assertStatus(404);
    }

    public function test_domains_disable_and_enable_round_trip(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->twice()->andReturn(['domain' => 'cycle.example.com']);
        $cli->shouldReceive('disableDomain')
            ->once()
            ->with('cycle.example.com', 'maintenance window')
            ->andReturn(['status' => 'success']);
        $cli->shouldReceive('enableDomain')
            ->once()
            ->with('cycle.example.com')
            ->andReturn(['status' => 'success']);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.disable', ['domain' => 'cycle.example.com']), ['why' => 'maintenance window'])
            ->assertOk()
            ->assertJsonPath('data.action', 'disable');

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.enable', ['domain' => 'cycle.example.com']))
            ->assertOk()
            ->assertJsonPath('data.action', 'enable');
    }

    public function test_domains_disable_404_when_missing(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->andReturn(null);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.disable', ['domain' => 'gone.example.com']))
            ->assertStatus(404);
    }

    public function test_domains_lifecycle_endpoints_require_auth(): void
    {
        $this->patchJson(route('api.domains.update', ['domain' => 'x.com']), ['description' => 'x'])->assertStatus(401);
        $this->postJson(route('api.domains.disable', ['domain' => 'x.com']))->assertStatus(401);
        $this->postJson(route('api.domains.enable', ['domain' => 'x.com']))->assertStatus(401);
    }

    public function test_domains_destroy_calls_cli_and_returns_ok(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->with('bye.example.com')->andReturn(['domain' => 'bye.example.com']);
        $cli->shouldReceive('deleteDomain')->once()->with('bye.example.com')->andReturn(['status' => 'success']);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->deleteJson(route('api.domains.destroy', ['domain' => 'bye.example.com']))
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('data.domain', 'bye.example.com');
    }

    public function test_domains_destroy_cleans_up_override_scratch_file(): void
    {
        $domain = 'cleanup.example.com';
        $dir = (string) config('virtualmin.api_override_dir');
        $path = $dir.'/'.$domain.'.txt';
        @mkdir($dir, 0755, true);
        file_put_contents($path, "template=business\nlanguage=bg\n");
        $this->assertFileExists($path);

        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->andReturn(['domain' => $domain]);
        $cli->shouldReceive('deleteDomain')->once()->andReturn(['status' => 'success']);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->deleteJson(route('api.domains.destroy', ['domain' => $domain]))
            ->assertOk();

        $this->assertFileDoesNotExist($path, 'destroy() should remove the per-call override scratch file');
    }

    public function test_domains_add_alias_queues_job_when_parent_exists(): void
    {
        Queue::fake();

        $cli = Mockery::mock(VirtualminCliService::class);
        // parent lookup -> exists; alias lookup -> does not exist yet
        $cli->shouldReceive('getDomain')->once()->with('site.sites.microweber.page')->andReturn(['domain' => 'site.sites.microweber.page']);
        $cli->shouldReceive('getDomain')->once()->with('shop.acme.com')->andReturn(null);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.aliases.store', ['domain' => 'site.sites.microweber.page']), [
                'alias_domain' => 'shop.acme.com',
            ])
            ->assertStatus(202)
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('data.parent', 'site.sites.microweber.page')
            ->assertJsonPath('data.alias_domain', 'shop.acme.com')
            ->assertJsonPath('data.status', 'accepted');

        Queue::assertPushed(AddVirtualminAliasJob::class, function ($job) {
            return $job->alias === 'shop.acme.com' && $job->parent === 'site.sites.microweber.page';
        });
    }

    public function test_domains_add_alias_validates_alias_domain_format(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.aliases.store', ['domain' => 'site.sites.microweber.page']), [
                'alias_domain' => 'not a domain!',
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    public function test_domains_add_alias_404s_when_parent_missing(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->with('ghost.sites.microweber.page')->andReturn(null);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.aliases.store', ['domain' => 'ghost.sites.microweber.page']), [
                'alias_domain' => 'shop.acme.com',
            ])
            ->assertStatus(404);
    }

    public function test_domains_add_alias_409s_when_alias_already_exists(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('getDomain')->once()->with('site.sites.microweber.page')->andReturn(['domain' => 'site.sites.microweber.page']);
        $cli->shouldReceive('getDomain')->once()->with('taken.acme.com')->andReturn(['domain' => 'taken.acme.com']);
        $this->app->instance(VirtualminCliService::class, $cli);

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.aliases.store', ['domain' => 'site.sites.microweber.page']), [
                'alias_domain' => 'taken.acme.com',
            ])
            ->assertStatus(409);
    }

    public function test_admin_login_token_404s_when_installation_missing(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.admin-login-token', ['domain' => 'ghost.sites.microweber.page']))
            ->assertStatus(404);
    }

    public function test_admin_login_token_returns_login_url_on_success(): void
    {
        MicroweberInstallation::create([
            'domain_name' => 'tenant.sites.microweber.page',
            'system_username' => 'tenant',
            'home_directory' => '/home/tenant',
            'installation_path' => '/home/tenant/microweber',
            'status' => 'active',
        ]);

        Process::fake([
            '*generate-admin-login-token*' => Process::result(output: 'Token: abc123XYZ'),
            '*' => Process::result(output: 'ok'),
        ]);

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.admin-login-token', ['domain' => 'tenant.sites.microweber.page']))
            ->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('data.login_url', 'https://tenant.sites.microweber.page/api/login_with_secret_key?key=abc123XYZ');
    }

    public function test_admin_login_token_500s_when_token_cannot_be_parsed(): void
    {
        MicroweberInstallation::create([
            'domain_name' => 'noparse.sites.microweber.page',
            'system_username' => 'noparse',
            'home_directory' => '/home/noparse',
            'installation_path' => '/home/noparse/microweber',
            'status' => 'active',
        ]);

        Process::fake([
            '*generate-admin-login-token*' => Process::result(output: 'no token here'),
            '*' => Process::result(output: 'ok'),
        ]);

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.admin-login-token', ['domain' => 'noparse.sites.microweber.page']))
            ->assertStatus(500);
    }

    public function test_admin_login_token_500s_when_cli_fails(): void
    {
        MicroweberInstallation::create([
            'domain_name' => 'clifail.sites.microweber.page',
            'system_username' => 'clifail',
            'home_directory' => '/home/clifail',
            'installation_path' => '/home/clifail/microweber',
            'status' => 'active',
        ]);

        Process::fake([
            '*generate-admin-login-token*' => Process::result(output: '', errorOutput: 'boom', exitCode: 1),
            '*' => Process::result(output: 'ok'),
        ]);

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.domains.admin-login-token', ['domain' => 'clifail.sites.microweber.page']))
            ->assertStatus(500)
            ->assertJsonPath('detail', 'boom');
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

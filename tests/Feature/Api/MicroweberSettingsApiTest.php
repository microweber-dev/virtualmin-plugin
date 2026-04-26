<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Jobs\ApplyEnvVarsToWebsites;
use App\Jobs\ApplyWhitelabelToWebsites;
use App\Jobs\ApplyWhmcsConnectorToWebsites;
use App\Models\ApiKey;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Covers /api/microweber/{settings,whitelabel,env-vars} —
 * the REST surface added in 60ee98 over the same Setting / branding
 * persistence the Filament pages write.
 */
class MicroweberSettingsApiTest extends TestCase
{
    use RefreshDatabase;

    protected array $authHeaders;

    protected function setUp(): void
    {
        parent::setUp();
        ApiKey::create(['name' => 'test', 'api_key' => 'k', 'api_secret' => 's']);
        $this->authHeaders = ['X-Api-Key' => 'k', 'X-Api-Secret' => 's'];
    }

    // ----------------------------------------------------------------
    // /api/microweber/settings
    // ----------------------------------------------------------------

    public function test_show_settings_returns_current_values(): void
    {
        Setting::set('default_install_type', 'standalone');

        $this->withHeaders($this->authHeaders)
            ->getJson(route('api.microweber.settings.show'))
            ->assertOk()
            ->assertJsonPath('data.settings.default_install_type', 'standalone');
    }

    public function test_update_settings_persists_and_overrides_config(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.settings.update'), [
                'default_install_type' => 'standalone',
                'default_db_driver'    => 'mysql',
            ])
            ->assertOk()
            ->assertJsonPath('data.changed.0', 'default_install_type')
            ->assertJsonPath('data.changed.1', 'default_db_driver');

        $this->assertSame('standalone', Setting::get('default_install_type'));
        $this->assertSame('mysql', Setting::get('default_db_driver'));
        // Same-request config override:
        $this->assertSame('standalone', config('virtualmin.default_install_type'));
    }

    public function test_update_settings_rejects_invalid_install_type(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.settings.update'), [
                'default_install_type' => 'rogue-type',
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    public function test_update_settings_400s_when_no_keys_supplied(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.settings.update'), [])
            ->assertStatus(400);
    }

    // ----------------------------------------------------------------
    // /api/microweber/whitelabel
    // ----------------------------------------------------------------

    public function test_show_whitelabel_reads_branding_file(): void
    {
        $base = sys_get_temp_dir() . '/mw-api-test-' . bin2hex(random_bytes(4));
        config(['virtualmin.shared_mw_path' => $base]);
        @mkdir("$base/storage", 0755, true);
        file_put_contents("$base/storage/branding_saas.json", '{"brand_name":"Acme"}');

        $this->withHeaders($this->authHeaders)
            ->getJson(route('api.microweber.whitelabel.show'))
            ->assertOk()
            ->assertJsonPath('data.branding.brand_name', 'Acme');

        @unlink("$base/storage/branding_saas.json");
        @rmdir("$base/storage");
        @rmdir($base);
    }

    public function test_update_whitelabel_with_branding_object_writes_and_dispatches(): void
    {
        $base = sys_get_temp_dir() . '/mw-api-test-' . bin2hex(random_bytes(4));
        config(['virtualmin.shared_mw_path' => $base]);
        Queue::fake();

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.whitelabel.update'), [
                'branding' => ['brand_name' => 'NewBrand', 'support_url' => 'https://x.test/help'],
            ])
            ->assertOk()
            ->assertJsonPath('data.branding.brand_name', 'NewBrand');

        $this->assertFileExists("$base/storage/branding_saas.json");
        $contents = file_get_contents("$base/storage/branding_saas.json");
        $this->assertStringContainsString('NewBrand', $contents);

        Queue::assertPushed(ApplyWhitelabelToWebsites::class);

        @unlink("$base/storage/branding_saas.json");
        @rmdir("$base/storage");
        @rmdir($base);
    }

    public function test_update_whitelabel_with_raw_string_parses_and_writes(): void
    {
        $base = sys_get_temp_dir() . '/mw-api-test-' . bin2hex(random_bytes(4));
        config(['virtualmin.shared_mw_path' => $base]);
        Queue::fake();

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.whitelabel.update'), [
                'raw' => '{"brand_name":"FromRaw"}',
            ])
            ->assertOk()
            ->assertJsonPath('data.branding.brand_name', 'FromRaw');

        @unlink("$base/storage/branding_saas.json");
        @rmdir("$base/storage");
        @rmdir($base);
    }

    public function test_update_whitelabel_branding_object_overrides_raw(): void
    {
        $base = sys_get_temp_dir() . '/mw-api-test-' . bin2hex(random_bytes(4));
        config(['virtualmin.shared_mw_path' => $base]);
        Queue::fake();

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.whitelabel.update'), [
                'raw'      => '{"brand_name":"FromRaw","custom":"keep-me"}',
                'branding' => ['brand_name' => 'FromObject'],
            ])
            ->assertOk()
            ->assertJsonPath('data.branding.brand_name', 'FromObject')
            ->assertJsonPath('data.branding.custom', 'keep-me'); // raw key preserved

        @unlink("$base/storage/branding_saas.json");
        @rmdir("$base/storage");
        @rmdir($base);
    }

    public function test_update_whitelabel_rejects_invalid_raw_json(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.whitelabel.update'), [
                'raw' => '{not json',
            ])
            ->assertStatus(422)
            ->assertJsonPath('status', 'error');
    }

    public function test_update_whitelabel_400s_when_no_payload_keys(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.whitelabel.update'), [])
            ->assertStatus(400);
    }

    // ----------------------------------------------------------------
    // /api/microweber/env-vars
    // ----------------------------------------------------------------

    public function test_show_env_vars_reads_setting_and_parses(): void
    {
        Setting::set('microweber.env_vars', "FOO=bar\nBAZ=qux");

        $this->withHeaders($this->authHeaders)
            ->getJson(route('api.microweber.env-vars.show'))
            ->assertOk()
            ->assertJsonPath('data.parsed.FOO', 'bar')
            ->assertJsonPath('data.parsed.BAZ', 'qux');
    }

    public function test_update_env_vars_with_object_persists_and_dispatches(): void
    {
        Queue::fake();

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.env-vars.update'), [
                'env_vars' => ['FOO' => 'bar', 'BAZ' => 'qux'],
            ])
            ->assertOk()
            ->assertJsonPath('data.parsed.FOO', 'bar')
            ->assertJsonPath('data.apply_queued', true);

        $persisted = Setting::get('microweber.env_vars');
        $this->assertStringContainsString('FOO=bar', (string) $persisted);
        $this->assertStringContainsString('BAZ=qux', (string) $persisted);

        Queue::assertPushed(ApplyEnvVarsToWebsites::class);
    }

    public function test_update_env_vars_with_raw_textarea(): void
    {
        Queue::fake();

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.env-vars.update'), [
                'env_vars_raw' => "# comment\nFOO=bar",
            ])
            ->assertOk()
            ->assertJsonPath('data.parsed.FOO', 'bar');
    }

    public function test_update_env_vars_apply_false_persists_without_dispatching(): void
    {
        Queue::fake();

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.env-vars.update'), [
                'env_vars' => ['FOO' => 'bar'],
                'apply'    => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.apply_queued', false);

        Queue::assertNotPushed(ApplyEnvVarsToWebsites::class);
        $this->assertNotNull(Setting::get('microweber.env_vars'));
    }

    public function test_update_env_vars_400s_when_no_payload_keys(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.env-vars.update'), [])
            ->assertStatus(400);
    }

    // ----------------------------------------------------------------
    // Auth gate
    // ----------------------------------------------------------------

    public function test_settings_endpoint_401s_without_auth_headers(): void
    {
        $this->getJson(route('api.microweber.settings.show'))
            ->assertStatus(401);
    }

    // ----------------------------------------------------------------
    // /api/microweber/whmcs-connector
    // ----------------------------------------------------------------

    public function test_show_whmcs_connector_returns_setting(): void
    {
        Setting::set(ApplyWhmcsConnectorToWebsites::SETTING_KEY, 'https://billing.test');

        $this->withHeaders($this->authHeaders)
            ->getJson(route('api.microweber.whmcs-connector.show'))
            ->assertOk()
            ->assertJsonPath('data.whmcs_url', 'https://billing.test');
    }

    public function test_update_whmcs_connector_persists_and_dispatches(): void
    {
        Queue::fake();

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.whmcs-connector.update'), [
                'whmcs_url' => 'https://billing.test',
            ])
            ->assertOk()
            ->assertJsonPath('data.apply_queued', true);

        $this->assertSame('https://billing.test', Setting::get(ApplyWhmcsConnectorToWebsites::SETTING_KEY));
        Queue::assertPushed(ApplyWhmcsConnectorToWebsites::class);
    }

    public function test_update_whmcs_connector_apply_false_skips_dispatch(): void
    {
        Queue::fake();

        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.whmcs-connector.update'), [
                'whmcs_url' => 'https://billing.test',
                'apply'     => false,
            ])
            ->assertOk()
            ->assertJsonPath('data.apply_queued', false);

        Queue::assertNotPushed(ApplyWhmcsConnectorToWebsites::class);
    }

    public function test_update_whmcs_connector_rejects_non_url(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.whmcs-connector.update'), [
                'whmcs_url' => 'not a url',
            ])
            ->assertStatus(422);
    }

    public function test_update_whmcs_connector_422s_when_url_missing(): void
    {
        $this->withHeaders($this->authHeaders)
            ->postJson(route('api.microweber.whmcs-connector.update'), [])
            ->assertStatus(422);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Setting;
use App\Providers\MicroweberSettingsServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_get_returns_default_when_key_is_missing(): void
    {
        $this->assertSame('fallback', Setting::get('nonexistent', 'fallback'));
    }

    public function test_get_returns_default_when_value_is_null(): void
    {
        Setting::create(['key' => 'k', 'value' => null]);
        $this->assertSame('default', Setting::get('k', 'default'));
    }

    public function test_set_upserts_value(): void
    {
        Setting::set('key1', 'first');
        $this->assertSame('first', Setting::get('key1'));

        Setting::set('key1', 'second');
        $this->assertSame('second', Setting::get('key1'));

        // Only one row — proves it's upsert, not insert.
        $this->assertSame(1, Setting::query()->where('key', 'key1')->count());
    }

    public function test_all_returns_flat_key_value_array(): void
    {
        Setting::set('a', 'A');
        Setting::set('b', 'B');

        $this->assertSame(['a' => 'A', 'b' => 'B'], Setting::all());
    }

    public function test_provider_overrides_config_when_setting_exists(): void
    {
        config(['virtualmin.default_install_type' => 'symlink']);
        Setting::set('default_install_type', 'standalone');

        // Re-boot the provider to mimic a fresh request.
        (new MicroweberSettingsServiceProvider($this->app))->boot();

        $this->assertSame('standalone', config('virtualmin.default_install_type'));
    }

    public function test_provider_leaves_config_alone_when_setting_missing(): void
    {
        config(['virtualmin.default_install_type' => 'symlink']);

        (new MicroweberSettingsServiceProvider($this->app))->boot();

        $this->assertSame('symlink', config('virtualmin.default_install_type'));
    }

    public function test_provider_leaves_config_alone_when_setting_value_empty(): void
    {
        config(['virtualmin.default_db_driver' => 'sqlite']);
        Setting::set('default_db_driver', '');

        (new MicroweberSettingsServiceProvider($this->app))->boot();

        $this->assertSame('sqlite', config('virtualmin.default_db_driver'));
    }

    public function test_provider_skips_boot_when_settings_table_is_missing(): void
    {
        config(['virtualmin.default_install_type' => 'symlink']);

        Schema::drop('microweber_settings');

        (new MicroweberSettingsServiceProvider($this->app))->boot();

        $this->assertSame('symlink', config('virtualmin.default_install_type'));
    }
}

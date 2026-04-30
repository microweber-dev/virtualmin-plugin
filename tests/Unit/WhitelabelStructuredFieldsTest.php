<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filament\Clusters\Microweber\Pages\Whitelabel;
use Tests\TestCase;

/**
 * Covers the structured-fields ↔ branding_saas.json mapping helpers
 * on the Whitelabel page. The Filament form-submit lifecycle itself
 * is exercised live; these tests pin the pure mapping logic so a
 * future refactor of `STRUCTURED_FIELDS` can't silently desync the
 * form keys from the JSON keys.
 */
class WhitelabelStructuredFieldsTest extends TestCase
{
    public function test_structured_fields_map_form_keys_to_json_keys(): void
    {
        $map = Whitelabel::STRUCTURED_FIELDS;

        // Form-side keys (the left-hand side of the mapping) are
        // what the Filament TextInputs bind to.
        $this->assertContains('brand_name', array_keys($map));
        $this->assertContains('license_key', array_keys($map));
        $this->assertContains('favicon_url', array_keys($map));
        $this->assertContains('logo_url', array_keys($map));
        $this->assertContains('support_url', array_keys($map));
        $this->assertContains('marketplace_url', array_keys($map));

        // JSON-side keys (the right-hand side) are what land in
        // branding_saas.json. These names are upstream-agreed —
        // changing them silently would break MW's branding load.
        $this->assertSame('brand_name', $map['brand_name']);
        $this->assertSame('license_key', $map['license_key']);
        $this->assertSame('favicon', $map['favicon_url']);   // form vs JSON key intentionally differ
        $this->assertSame('logo', $map['logo_url']);      // ditto
        $this->assertSame('support_url', $map['support_url']);
        $this->assertSame('marketplace_url', $map['marketplace_url']);
    }

    public function test_try_decode_returns_array_for_valid_json(): void
    {
        $this->assertSame(['brand_name' => 'Acme'], Whitelabel::tryDecode('{"brand_name":"Acme"}'));
    }

    public function test_try_decode_returns_null_for_invalid_json(): void
    {
        $this->assertNull(Whitelabel::tryDecode('{not json'));
    }

    public function test_try_decode_returns_null_for_non_object_top_level(): void
    {
        $this->assertNull(Whitelabel::tryDecode('"just a string"'));
        $this->assertNull(Whitelabel::tryDecode('42'));
    }

    public function test_try_decode_returns_array_for_empty_object(): void
    {
        $this->assertSame([], Whitelabel::tryDecode('{}'));
    }

    public function test_branding_path_uses_configured_shared_path(): void
    {
        config(['virtualmin.shared_mw_path' => '/custom/shared']);
        $this->assertSame('/custom/shared/storage/branding_saas.json', Whitelabel::brandingPath());
    }

    public function test_branding_path_falls_back_to_default(): void
    {
        config(['virtualmin.shared_mw_path' => null]);
        $this->assertSame('/usr/share/microweber/latest/storage/branding_saas.json', Whitelabel::brandingPath());
    }

    public function test_read_returns_empty_object_when_file_missing(): void
    {
        config(['virtualmin.shared_mw_path' => '/tmp/never-exists-'.bin2hex(random_bytes(4))]);
        $this->assertSame('{}', Whitelabel::readBrandingJson());
    }

    public function test_read_returns_empty_object_when_branding_path_is_a_broken_symlink(): void
    {
        $base = sys_get_temp_dir().'/mw-wl-test-'.bin2hex(random_bytes(4));
        $path = $base.'/storage/branding_saas.json';
        @mkdir(dirname($path), 0755, true);
        symlink($path, $path);
        config(['virtualmin.shared_mw_path' => $base]);

        $this->assertSame('{}', Whitelabel::readBrandingJson());

        @unlink($path);
        @rmdir(dirname($path));
        @rmdir($base);
    }

    public function test_atomic_write_creates_dir_and_renames_into_place(): void
    {
        $base = sys_get_temp_dir().'/mw-wl-test-'.bin2hex(random_bytes(4));
        config(['virtualmin.shared_mw_path' => $base]);

        Whitelabel::writeBrandingJsonAtomic('{"brand_name":"Test"}');

        $path = Whitelabel::brandingPath();
        $this->assertFileExists($path);
        $this->assertSame('{"brand_name":"Test"}', file_get_contents($path));

        // No leftover tmp files
        $tmps = glob(dirname($path).'/*.tmp.*');
        $this->assertSame([], $tmps);

        @unlink($path);
        @rmdir(dirname($path));
        @rmdir($base);
    }

    public function test_atomic_write_replaces_a_broken_existing_symlink(): void
    {
        $base = sys_get_temp_dir().'/mw-wl-test-'.bin2hex(random_bytes(4));
        $path = $base.'/storage/branding_saas.json';
        @mkdir(dirname($path), 0755, true);
        symlink($path, $path);
        config(['virtualmin.shared_mw_path' => $base]);

        Whitelabel::writeBrandingJsonAtomic('{"brand_name":"Fixed"}');

        $this->assertFileExists($path);
        $this->assertFalse(is_link($path));
        $this->assertSame('{"brand_name":"Fixed"}', file_get_contents($path));

        @unlink($path);
        @rmdir(dirname($path));
        @rmdir($base);
    }
}

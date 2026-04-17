<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\MicroweberInstallation;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Unit tests for the MicroweberInstallation Eloquent model.
 *
 * Covers the three kinds of model surface callers depend on:
 *
 *  - Default attributes + schema constraints (status default, unique
 *    domain_name) so a row that travels through Filament resources and
 *    the webhook handler never arrives in an inconsistent state.
 *  - Scopes used by the Domains page, ServerStatus widget and
 *    MicroweberInstallationService for queryable status filters.
 *  - Accessors used by the Domains blade view + any future e-mail /
 *    notification builders that want human-friendly URLs.
 */
class MicroweberInstallationTest extends TestCase
{
    use RefreshDatabase;

    protected function make(array $overrides = []): MicroweberInstallation
    {
        return MicroweberInstallation::create(array_merge([
            'domain_name'       => 'example.test',
            'system_username'   => 'example',
            'home_directory'    => '/home/example',
            'installation_path' => '/home/example/microweber',
        ], $overrides));
    }

    // --------------------------------------------------------------
    // Default attributes + schema
    // --------------------------------------------------------------

    public function test_new_row_defaults_status_to_active(): void
    {
        $install = $this->make();
        $this->assertSame(MicroweberInstallation::STATUS_ACTIVE, $install->status);
    }

    public function test_domain_name_is_unique(): void
    {
        $this->make(['domain_name' => 'dup.test']);

        $this->expectException(QueryException::class);
        $this->make([
            'domain_name'       => 'dup.test',
            'system_username'   => 'other',
            'home_directory'    => '/home/other',
            'installation_path' => '/home/other/microweber',
        ]);
    }

    // --------------------------------------------------------------
    // Scopes
    // --------------------------------------------------------------

    public function test_active_disabled_errored_scopes(): void
    {
        $this->make(['domain_name' => 'a.test', 'system_username' => 'a', 'home_directory' => '/home/a', 'installation_path' => '/home/a/microweber', 'status' => MicroweberInstallation::STATUS_ACTIVE]);
        $this->make(['domain_name' => 'b.test', 'system_username' => 'b', 'home_directory' => '/home/b', 'installation_path' => '/home/b/microweber', 'status' => MicroweberInstallation::STATUS_DISABLED]);
        $this->make(['domain_name' => 'c.test', 'system_username' => 'c', 'home_directory' => '/home/c', 'installation_path' => '/home/c/microweber', 'status' => MicroweberInstallation::STATUS_ERROR]);

        $this->assertSame(1, MicroweberInstallation::active()->count());
        $this->assertSame(1, MicroweberInstallation::disabled()->count());
        $this->assertSame(1, MicroweberInstallation::errored()->count());

        $this->assertSame('a.test', MicroweberInstallation::active()->first()->domain_name);
        $this->assertSame('b.test', MicroweberInstallation::disabled()->first()->domain_name);
        $this->assertSame('c.test', MicroweberInstallation::errored()->first()->domain_name);
    }

    public function test_for_domain_scope_matches_exact(): void
    {
        $this->make(['domain_name' => 'match.test']);
        $this->make(['domain_name' => 'other.test', 'system_username' => 'other', 'home_directory' => '/home/other', 'installation_path' => '/home/other/microweber']);

        $this->assertSame(1, MicroweberInstallation::forDomain('match.test')->count());
        $this->assertSame(0, MicroweberInstallation::forDomain('no.such.test')->count());
    }

    public function test_for_user_scope_matches_system_username(): void
    {
        $this->make(['domain_name' => 'a.test', 'system_username' => 'alice', 'home_directory' => '/home/alice', 'installation_path' => '/home/alice/microweber']);
        $this->make(['domain_name' => 'a2.test', 'system_username' => 'alice', 'home_directory' => '/home/alice', 'installation_path' => '/home/alice/second']);
        $this->make(['domain_name' => 'b.test', 'system_username' => 'bob', 'home_directory' => '/home/bob', 'installation_path' => '/home/bob/microweber']);

        $this->assertSame(2, MicroweberInstallation::forUser('alice')->count());
        $this->assertSame(1, MicroweberInstallation::forUser('bob')->count());
    }

    // --------------------------------------------------------------
    // Accessors
    // --------------------------------------------------------------

    public function test_template_accessor_defaults_when_blank(): void
    {
        $i = $this->make();
        $this->assertSame('Default', $i->template);

        $i->template = '';
        $this->assertSame('Default', $i->template);

        $i->template = 'Big2';
        $this->assertSame('Big2', $i->template);
    }

    public function test_public_and_storage_path_accessors_build_from_installation_path(): void
    {
        $i = $this->make(['installation_path' => '/home/example/microweber']);

        $this->assertSame('/home/example/microweber/public', $i->public_path);
        $this->assertSame('/home/example/microweber/storage', $i->storage_path);
    }

    public function test_public_and_storage_path_accessors_tolerate_trailing_slash(): void
    {
        $i = $this->make(['installation_path' => '/home/example/microweber/']);

        $this->assertSame('/home/example/microweber/public', $i->public_path);
        $this->assertSame('/home/example/microweber/storage', $i->storage_path);
    }

    public function test_admin_and_frontend_url_accessors(): void
    {
        $i = $this->make(['domain_name' => 'shop.test']);

        $this->assertSame('https://shop.test', $i->frontend_url);
        $this->assertSame('https://shop.test/admin', $i->admin_url);
    }

    public function test_is_symlink_install_flag(): void
    {
        $symlink    = $this->make(['domain_name' => 'sym.test', 'system_username' => 'sym', 'home_directory' => '/home/sym', 'installation_path' => '/home/sym/microweber', 'installation_type' => MicroweberInstallation::TYPE_SYMLINK]);
        $standalone = $this->make(['domain_name' => 'sa.test',  'system_username' => 'sa',  'home_directory' => '/home/sa',  'installation_path' => '/home/sa/microweber',  'installation_type' => MicroweberInstallation::TYPE_STANDALONE]);
        $nullType   = $this->make(['domain_name' => 'nt.test',  'system_username' => 'nt',  'home_directory' => '/home/nt',  'installation_path' => '/home/nt/microweber']);

        $this->assertTrue($symlink->is_symlink_install);
        $this->assertFalse($standalone->is_symlink_install);
        $this->assertFalse($nullType->is_symlink_install);
    }

    // --------------------------------------------------------------
    // Status constants
    // --------------------------------------------------------------

    public function test_status_constants_match_documented_values(): void
    {
        // Nail these down: Filament enum options, CLI commands and
        // the service's match() all assume these exact strings.
        $this->assertSame('active',   MicroweberInstallation::STATUS_ACTIVE);
        $this->assertSame('disabled', MicroweberInstallation::STATUS_DISABLED);
        $this->assertSame('error',    MicroweberInstallation::STATUS_ERROR);
    }

    public function test_type_constants_match_documented_values(): void
    {
        $this->assertSame('symlink',    MicroweberInstallation::TYPE_SYMLINK);
        $this->assertSame('standalone', MicroweberInstallation::TYPE_STANDALONE);
    }
}

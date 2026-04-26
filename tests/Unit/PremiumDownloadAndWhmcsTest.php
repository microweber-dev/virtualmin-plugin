<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Filament\Clusters\Microweber\Pages\Whitelabel;
use App\Jobs\ApplyWhmcsConnectorToWebsites;
use App\Jobs\DownloadMicroweber;
use App\Models\MicroweberInstallation;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use MicroweberPackages\SharedServerScripts\MicroweberWhmcsConnector;
use Mockery;
use Tests\TestCase;

class PremiumDownloadAndWhmcsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Log::spy();
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    // ----------------------------------------------------------------
    // DownloadMicroweber::resolveLicenseKey
    // ----------------------------------------------------------------

    public function test_resolve_license_key_returns_value_from_branding_json(): void
    {
        $base = sys_get_temp_dir() . '/mw-license-test-' . bin2hex(random_bytes(4));
        config(['virtualmin.shared_mw_path' => $base]);
        @mkdir("$base/storage", 0755, true);
        file_put_contents("$base/storage/branding_saas.json", '{"license_key":"PREMIUM-KEY-1234"}');

        $job = new DownloadMicroweber();

        $this->assertSame('PREMIUM-KEY-1234', $job->resolveLicenseKey());

        @unlink("$base/storage/branding_saas.json");
        @rmdir("$base/storage");
        @rmdir($base);
    }

    public function test_resolve_license_key_returns_empty_when_branding_missing(): void
    {
        config(['virtualmin.shared_mw_path' => '/tmp/never-' . bin2hex(random_bytes(4))]);

        $this->assertSame('', (new DownloadMicroweber())->resolveLicenseKey());
    }

    public function test_resolve_license_key_returns_empty_when_key_absent(): void
    {
        $base = sys_get_temp_dir() . '/mw-license-test-' . bin2hex(random_bytes(4));
        config(['virtualmin.shared_mw_path' => $base]);
        @mkdir("$base/storage", 0755, true);
        file_put_contents("$base/storage/branding_saas.json", '{"brand_name":"Acme"}');

        $this->assertSame('', (new DownloadMicroweber())->resolveLicenseKey());

        @unlink("$base/storage/branding_saas.json");
        @rmdir("$base/storage");
        @rmdir($base);
    }

    public function test_resolve_license_key_trims_whitespace(): void
    {
        $base = sys_get_temp_dir() . '/mw-license-test-' . bin2hex(random_bytes(4));
        config(['virtualmin.shared_mw_path' => $base]);
        @mkdir("$base/storage", 0755, true);
        file_put_contents("$base/storage/branding_saas.json", '{"license_key":"  KEY-WITH-SPACES  "}');

        $this->assertSame('KEY-WITH-SPACES', (new DownloadMicroweber())->resolveLicenseKey());

        @unlink("$base/storage/branding_saas.json");
        @rmdir("$base/storage");
        @rmdir($base);
    }

    // ----------------------------------------------------------------
    // ApplyWhmcsConnectorToWebsites
    // ----------------------------------------------------------------

    public function test_whmcs_apply_returns_early_when_url_unset(): void
    {
        $job = new class extends ApplyWhmcsConnectorToWebsites {
            public bool $connectorMade = false;
            protected function makeConnector(): MicroweberWhmcsConnector
            {
                $this->connectorMade = true;
                return new MicroweberWhmcsConnector();
            }
        };
        $job->handle();

        $this->assertFalse($job->connectorMade);
    }

    public function test_whmcs_apply_walks_every_install_and_writes(): void
    {
        Setting::set(ApplyWhmcsConnectorToWebsites::SETTING_KEY, 'https://billing.test');

        $tmpA = sys_get_temp_dir() . '/mw-test-' . bin2hex(random_bytes(4));
        $tmpB = sys_get_temp_dir() . '/mw-test-' . bin2hex(random_bytes(4));
        @mkdir($tmpA);
        @mkdir($tmpB);

        MicroweberInstallation::create([
            'domain_name'       => 'a.test',
            'system_username'   => 'a',
            'home_directory'    => $tmpA,
            'installation_path' => $tmpA,
            'status'            => MicroweberInstallation::STATUS_ACTIVE,
        ]);
        MicroweberInstallation::create([
            'domain_name'       => 'b.test',
            'system_username'   => 'b',
            'home_directory'    => $tmpB,
            'installation_path' => $tmpB,
            'status'            => MicroweberInstallation::STATUS_ACTIVE,
        ]);

        $connector = Mockery::mock(MicroweberWhmcsConnector::class);
        $connector->shouldReceive('setPath')->twice();
        $connector->shouldReceive('setUrl')->twice()->with('https://billing.test');
        $connector->shouldReceive('setDomainName')->twice();
        $connector->shouldReceive('applySettingsToPath')->twice();

        $job = new class ($connector) extends ApplyWhmcsConnectorToWebsites {
            public function __construct(private MicroweberWhmcsConnector $injected) {}
            protected function makeConnector(): MicroweberWhmcsConnector
            {
                return $this->injected;
            }
        };
        $job->handle();
        $this->addToAssertionCount(1);

        @rmdir($tmpA);
        @rmdir($tmpB);
    }

    public function test_whmcs_apply_skips_install_with_missing_path(): void
    {
        Setting::set(ApplyWhmcsConnectorToWebsites::SETTING_KEY, 'https://billing.test');

        MicroweberInstallation::create([
            'domain_name'       => 'gone.test',
            'system_username'   => 'gone',
            'home_directory'    => '/tmp/never-' . bin2hex(random_bytes(4)),
            'installation_path' => '/tmp/never-' . bin2hex(random_bytes(4)),
            'status'            => MicroweberInstallation::STATUS_ACTIVE,
        ]);

        $connector = Mockery::mock(MicroweberWhmcsConnector::class);
        $connector->shouldNotReceive('applySettingsToPath');

        $job = new class ($connector) extends ApplyWhmcsConnectorToWebsites {
            public function __construct(private MicroweberWhmcsConnector $injected) {}
            protected function makeConnector(): MicroweberWhmcsConnector
            {
                return $this->injected;
            }
        };
        $job->handle();
        $this->addToAssertionCount(1);
    }
}

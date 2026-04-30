<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Clusters\Microweber\Pages\Whitelabel;
use App\Jobs\ApplyWhitelabelToWebsites;
use App\Jobs\ApplyWhmcsConnectorToWebsites;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Tests\TestCase;

class WhitelabelPageTest extends TestCase
{
    use RefreshDatabase;

    private string $sharedPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sharedPath = sys_get_temp_dir().'/mw-whitelabel-page-'.bin2hex(random_bytes(4));
        config(['virtualmin.shared_mw_path' => $this->sharedPath]);
    }

    protected function tearDown(): void
    {
        @unlink($this->sharedPath.'/storage/branding_saas.json');
        @rmdir($this->sharedPath.'/storage');
        @rmdir($this->sharedPath);

        parent::tearDown();
    }

    public function test_whitelabel_route_is_registered(): void
    {
        $this->assertTrue(
            Route::has('filament.admin.pages.whitelabel'),
            'The Whitelabel page route must stay registered for operators to access /admin/whitelabel.',
        );
    }

    public function test_save_writes_branding_json_and_queues_apply_jobs(): void
    {
        Queue::fake();

        Livewire::test(Whitelabel::class)
            ->set('data.branding_json', '{"custom":"keep-me","brand_name":"from-raw"}')
            ->set('data.brand_name', 'Acme Cloud')
            ->set('data.support_url', 'https://example.test/help')
            ->set('data.whmcs_url', 'https://billing.example.test')
            ->call('save');

        $path = $this->sharedPath.'/storage/branding_saas.json';
        $this->assertFileExists($path);

        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('Acme Cloud', $decoded['brand_name']);
        $this->assertSame('https://example.test/help', $decoded['support_url']);
        $this->assertSame('keep-me', $decoded['custom']);

        $this->assertSame(
            'https://billing.example.test',
            Setting::get(ApplyWhmcsConnectorToWebsites::SETTING_KEY, ''),
        );

        Queue::assertPushed(ApplyWhitelabelToWebsites::class);
        Queue::assertPushed(ApplyWhmcsConnectorToWebsites::class);
    }
}

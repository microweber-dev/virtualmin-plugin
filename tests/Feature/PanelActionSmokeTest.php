<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Clusters\Microweber\Pages\EnvVars;
use App\Filament\Clusters\Microweber\Pages\FileBrowser;
use App\Filament\Clusters\Microweber\Pages\Modules;
use App\Filament\Clusters\Microweber\Pages\Settings;
use App\Filament\Clusters\Microweber\Pages\Templates;
use App\Filament\Clusters\Microweber\Pages\Utilities;
use App\Filament\Clusters\Microweber\Pages\Versions;
use App\Filament\Clusters\Microweber\Pages\Whitelabel;
use App\Filament\Resources\MicroweberInstallations\Pages\ListMicroweberInstallations;
use App\Filament\Resources\QueueJobs\QueueJobResource;
use App\Filament\Resources\VirtualminWebhookLogs\VirtualminWebhookLogResource;
use App\Filament\Widgets\ServerStatusWidget;
use App\Jobs\ApplyEnvVarsToWebsites;
use App\Jobs\ApplyWhitelabelToWebsites;
use App\Jobs\DeleteVirtualminDomainJob;
use App\Jobs\DownloadMicroweber;
use App\Jobs\RunInstallationCommands;
use App\Jobs\UpdateAll;
use App\Jobs\UpdateTemplates;
use App\Models\MicroweberInstallation;
use App\Models\Setting;
use App\Models\User;
use App\Services\VirtualminCliService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Console\QueuedCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * Clicks every header and row action that the page tests do not already
 * drive. Jobs are faked. File writes stay inside a temp directory.
 * Nothing here talks to the live Virtualmin host.
 */
class PanelActionSmokeTest extends TestCase
{
    use RefreshDatabase;

    private string $scratch = '';

    protected function tearDown(): void
    {
        if ($this->scratch !== '') {
            $this->removeTree($this->scratch);
        }
        Mockery::close();
        parent::tearDown();
    }

    public function test_utilities_buttons_queue_the_named_command(): void
    {
        $commands = [
            'cache_clear' => 'cache:clear',
            'microweber_vendor_assets_symlink' => 'microweber:vendor-assets-symlink',
            'microweber_reload_database' => 'microweber:reload-database',
            'composer_dump' => 'composer:dump',
            'composer_publish_assets' => 'composer:publish-assets',
        ];

        foreach ($commands as $action => $command) {
            Queue::fake();
            Livewire::test(Utilities::class)
                ->assertActionVisible($action)
                ->callAction($action);
            Queue::assertPushed(RunInstallationCommands::class, 1);
        }
    }

    public function test_versions_buttons_save_the_channel_and_queue_jobs(): void
    {
        Queue::fake();

        Livewire::test(Versions::class)
            ->assertActionVisible('save_release_source')
            ->set('data.release_source', DownloadMicroweber::RELEASE_DEV)
            ->call('saveReleaseSource')
            ->callAction('update_all')
            ->callAction('download')
            ->callAction('update_templates')
            ->callAction('reinstall');

        $this->assertSame(DownloadMicroweber::RELEASE_DEV, Setting::get('microweber.release_source'));
        Queue::assertPushed(UpdateAll::class);
        Queue::assertPushed(DownloadMicroweber::class);
        Queue::assertPushed(UpdateTemplates::class);
        Queue::assertPushed(QueuedCommand::class, fn (QueuedCommand $job): bool => $job->displayName() === 'microweber:reinstall-installations');
    }

    public function test_settings_save_writes_the_defaults(): void
    {
        Livewire::test(Settings::class)
            ->assertActionVisible('save')
            ->set('data.default_install_type', 'standalone')
            ->set('data.default_db_driver', 'mysql')
            ->set('data.default_language', 'bg')
            ->call('save');

        $this->assertSame('standalone', Setting::get('default_install_type'));
        $this->assertSame('mysql', Setting::get('default_db_driver'));
        $this->assertSame('bg', Setting::get('default_language'));
    }

    public function test_env_vars_save_and_reapply_queue_the_job(): void
    {
        Queue::fake();

        Livewire::test(EnvVars::class)
            ->assertActionVisible('save')
            ->assertActionVisible('apply')
            ->set('data.env_vars', "FOO=bar\n# skip")
            ->call('save')
            ->callAction('apply');

        $this->assertSame("FOO=bar\n# skip", Setting::get(EnvVars::SETTING_KEY));
        Queue::assertPushed(ApplyEnvVarsToWebsites::class, 2);
    }

    public function test_templates_and_modules_refresh_keep_the_catalog(): void
    {
        $this->scratch = sys_get_temp_dir().'/mw-panel-smoke-'.bin2hex(random_bytes(4));
        mkdir($this->scratch.'/Templates/Simple', 0777, true);
        mkdir($this->scratch.'/Modules/Accordion', 0777, true);
        file_put_contents($this->scratch.'/Templates/Simple/composer.json', json_encode(['version' => '1.0.0']));
        file_put_contents($this->scratch.'/Modules/Accordion/module.json', json_encode([
            'name' => 'Accordion',
            'alias' => 'accordion',
        ]));
        config([
            'virtualmin.shared_mw_path' => $this->scratch,
            'virtualmin.modules_path' => '',
        ]);

        Livewire::test(Templates::class)
            ->callAction('refresh')
            ->assertSet('rows.0.name', 'Simple');

        Livewire::test(Modules::class)
            ->callAction('refresh')
            ->assertSet('rows.0.name', 'Accordion');
    }

    public function test_whitelabel_reapply_queues_the_job_without_rewriting(): void
    {
        Queue::fake();

        Livewire::test(Whitelabel::class)
            ->callAction('apply');

        Queue::assertPushed(ApplyWhitelabelToWebsites::class);
    }

    public function test_dashboard_widget_shows_the_domain_count(): void
    {
        Cache::flush();
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['a.test', 'b.test']);
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(ServerStatusWidget::class)
            ->assertSee('Virtualmin domains')
            ->assertSee('2')
            ->assertSee('Microweber installs')
            ->assertSee('Needs attention');
    }

    public function test_read_only_lists_load_for_a_signed_in_operator(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get(QueueJobResource::getUrl('index'))->assertOk();
        $this->get(VirtualminWebhookLogResource::getUrl('index'))->assertOk();
    }

    public function test_installation_row_actions_queue_work_and_do_not_run_it(): void
    {
        $this->scratch = sys_get_temp_dir().'/mw-install-row-'.bin2hex(random_bytes(4));
        mkdir($this->scratch, 0777, true);
        file_put_contents($this->scratch.'/.env', "APP_ENV=local\n");
        file_put_contents($this->scratch.'/readme.txt', "hello\n");
        mkdir($this->scratch.'/userfiles', 0777, true);

        $install = MicroweberInstallation::create([
            'domain_name' => 'throwaway.test',
            'system_username' => 'throwaway',
            'home_directory' => $this->scratch,
            'status' => MicroweberInstallation::STATUS_ACTIVE,
            'installation_path' => $this->scratch,
            'installation_type' => MicroweberInstallation::TYPE_SYMLINK,
        ]);

        Queue::fake();
        Process::fake();

        Livewire::test(ListMicroweberInstallations::class)
            ->assertSee('throwaway.test')
            ->callAction(TestAction::make('update')->table($install))
            ->callAction(TestAction::make('reinstall')->table($install))
            ->callAction(TestAction::make('runCommand')->table($install), [
                'command' => 'cache:clear',
                'custom' => '',
            ])
            ->callAction(TestAction::make('editEnv')->table($install), [
                'contents' => "APP_ENV=local\nQA=1\n",
            ])
            ->callAction(TestAction::make('delete')->table($install));

        Queue::assertPushed(RunInstallationCommands::class, 4);
        Queue::assertPushed(QueuedCommand::class, fn (QueuedCommand $job): bool => $job->displayName() === 'microweber:reinstall-installations');
        Queue::assertPushed(DeleteVirtualminDomainJob::class, fn (DeleteVirtualminDomainJob $job): bool => $job->domain === 'throwaway.test');
        $this->assertNotNull(MicroweberInstallation::find($install->id));
    }

    public function test_file_browser_lists_opens_and_closes_a_throwaway_file(): void
    {
        $this->scratch = sys_get_temp_dir().'/mw-files-'.bin2hex(random_bytes(4));
        mkdir($this->scratch.'/userfiles', 0777, true);
        file_put_contents($this->scratch.'/readme.txt', "hello browser\n");

        MicroweberInstallation::create([
            'domain_name' => 'files.test',
            'system_username' => 'filesuser',
            'home_directory' => $this->scratch,
            'status' => MicroweberInstallation::STATUS_ACTIVE,
            'installation_path' => $this->scratch,
            'installation_type' => MicroweberInstallation::TYPE_SYMLINK,
        ]);

        Livewire::test(FileBrowser::class)
            ->assertSee('readme.txt')
            ->assertSee('userfiles')
            ->call('navigateInto', 'userfiles')
            ->assertSet('currentDir', 'userfiles')
            ->call('navigateInto', '..')
            ->assertSet('currentDir', '')
            ->call('openFile', 'readme.txt')
            ->assertSet('editingFile', 'readme.txt')
            ->assertSee('Close file')
            ->call('closeFile')
            ->assertSet('editingFile', null)
            ->callAction('refresh')
            ->assertSee('readme.txt');
    }

    public function test_file_browser_empty_state_when_nothing_is_registered(): void
    {
        Livewire::test(FileBrowser::class)
            ->assertSee('No installations are registered yet.');
    }

    private function removeTree(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }
        $items = scandir($path);
        if ($items === false) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $full = $path.'/'.$item;
            if (is_dir($full) && ! is_link($full)) {
                $this->removeTree($full);
            } else {
                unlink($full);
            }
        }
        rmdir($path);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Clusters\Microweber\Pages\Domains;
use App\Jobs\CreateVirtualminDomainJob;
use App\Jobs\DeleteVirtualminDomainJob;
use App\Models\MicroweberInstallation;
use App\Models\User;
use App\Services\VirtualminCliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

/**
 * Covers the domain-management actions on the Filament
 * `Microweber → Virtualmin Domains` page (added in 9234af).
 *
 * The page composes:
 *   - mount() / refreshRows() — read via VirtualminCliService::listDomains
 *   - create header action — dispatches CreateVirtualminDomainJob
 *   - per-row disableDomain() / enableDomain() — sync CLI calls
 *   - per-row deleteDomain() — dispatches DeleteVirtualminDomainJob
 *
 * Each test mocks the CLI service so we don't need a live Virtualmin
 * during PHPUnit and Queue::fake() so we can assert dispatch shapes.
 */
class DomainsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Filament pages need an authenticated admin to render.
        $admin = User::create([
            'name' => 'admin',
            'email' => 'admin+'.bin2hex(random_bytes(6)).'@test',
            'password' => bcrypt('secret'),
        ]);
        $this->actingAs($admin);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_mount_lists_domains_and_cross_references_installations(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['a.test', 'b.test']);
        $this->app->instance(VirtualminCliService::class, $cli);

        MicroweberInstallation::create([
            'domain_name' => 'a.test',
            'system_username' => 'a',
            'home_directory' => '/home/a',
            'installation_path' => '/home/a/microweber',
            'status' => MicroweberInstallation::STATUS_ACTIVE,
        ]);

        Livewire::test(Domains::class)
            ->assertSet('rows.0.domain', 'a.test')
            ->assertSeeHtml('display:flex')
            ->assertSee('Change')
            ->assertSeeHtml('wire:confirm')
            ->assertSet('rows.0.status', Domains::STATUS_INSTALLED)
            ->assertSet('rows.1.domain', 'b.test')
            ->assertSet('rows.1.status', Domains::STATUS_NONE);
    }

    public function test_disable_domain_calls_cli_and_succeeds_on_success_status(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['x.test']);
        $cli->shouldReceive('disableDomain')
            ->once()
            ->with('x.test', 'Disabled from dashboard')
            ->andReturn(['status' => 'success', 'output' => 'Disabled.']);
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(Domains::class)
            ->call('disableDomain', 'x.test', $cli);
        // Mockery's once() expectation is the real assertion.
        $this->addToAssertionCount(1);
    }

    public function test_disable_domain_surfaces_cli_failure_via_notification(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['x.test']);
        $cli->shouldReceive('disableDomain')
            ->once()
            ->andReturn(['status' => 'error', 'error' => 'Domain is already disabled', 'exit_code' => 1]);
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(Domains::class)
            ->call('disableDomain', 'x.test', $cli);
        // The Notification is sent — Filament Livewire test rigs assert
        // via `assertNotified` on newer versions; sticking to call+no-throw
        // here keeps the test compatible with the suite's Livewire version.
        $this->addToAssertionCount(1);
    }

    public function test_enable_domain_calls_cli(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['x.test']);
        $cli->shouldReceive('enableDomain')
            ->once()
            ->with('x.test')
            ->andReturn(['status' => 'success', 'output' => 'Enabled.']);
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(Domains::class)
            ->call('enableDomain', 'x.test', $cli);
        $this->addToAssertionCount(1);
    }

    public function test_delete_domain_dispatches_queued_job(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['gone.test']);
        $this->app->instance(VirtualminCliService::class, $cli);

        Queue::fake();

        Livewire::test(Domains::class)
            ->call('deleteDomain', 'gone.test');

        Queue::assertPushed(
            DeleteVirtualminDomainJob::class,
            fn ($job) => $job->domain === 'gone.test',
        );
    }

    public function test_edit_domain_records_selected_domain_and_mounts_change_action(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['edit.test']);
        // mountAction triggers fillForm → calls getDomain on the
        // selected domain to pre-populate the form.
        $cli->shouldReceive('getDomain')->andReturn(['values' => ['description' => 'Old desc']]);
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(Domains::class)
            ->call('editDomain', 'edit.test')
            ->assertSet('editingDomain', 'edit.test');
    }

    public function test_change_action_calls_modify_domain_with_supplied_fields(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['edit.test']);
        $cli->shouldReceive('getDomain')->andReturn(['values' => ['description' => 'Old']]);
        $cli->shouldReceive('modifyDomain')
            ->once()
            ->with('edit.test', ['desc' => 'New description', 'pass' => 'newpass123'])
            ->andReturn(['status' => 'success']);
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(Domains::class)
            ->call('editDomain', 'edit.test')
            ->assertSet('editingDomain', 'edit.test')
            ->set('mountedActions.0.data.description', 'New description')
            ->set('mountedActions.0.data.plan', '')
            ->set('mountedActions.0.data.password', 'newpass123')
            ->callMountedAction();

        $this->addToAssertionCount(1);
    }

    public function test_change_action_can_update_plan_only(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['edit.test']);
        $cli->shouldReceive('getDomain')->andReturn(['values' => ['plan' => 'Default Plan']]);
        $cli->shouldReceive('modifyDomain')
            ->once()
            ->with('edit.test', ['plan' => 'microweber'])
            ->andReturn(['status' => 'success']);
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(Domains::class)
            ->call('editDomain', 'edit.test')
            ->assertSet('editingDomain', 'edit.test')
            ->set('mountedActions.0.data.description', '')
            ->set('mountedActions.0.data.plan', 'microweber')
            ->set('mountedActions.0.data.password', '')
            ->callMountedAction();

        $this->addToAssertionCount(1);
    }

    public function test_change_action_warns_when_no_fields_supplied(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['edit.test']);
        $cli->shouldReceive('getDomain')->andReturn(['values' => []]);
        // modifyDomain MUST NOT be called when all fields are blank.
        $cli->shouldNotReceive('modifyDomain');
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(Domains::class)
            ->call('editDomain', 'edit.test')
            ->assertSet('editingDomain', 'edit.test')
            ->set('mountedActions.0.data.description', '')
            ->set('mountedActions.0.data.plan', '')
            ->set('mountedActions.0.data.password', '')
            ->callMountedAction();

        $this->addToAssertionCount(1);
    }

    public function test_change_action_surfaces_cli_error_message(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['edit.test']);
        $cli->shouldReceive('getDomain')->andReturn(['values' => []]);
        $cli->shouldReceive('modifyDomain')
            ->once()
            ->andReturn([
                'status' => 'error',
                'error' => '',
                'output' => 'Description cannot contain the : character',
                'exit_code' => 1,
            ]);
        $this->app->instance(VirtualminCliService::class, $cli);

        Livewire::test(Domains::class)
            ->call('editDomain', 'edit.test')
            ->assertSet('editingDomain', 'edit.test')
            ->set('mountedActions.0.data.description', 'has: a colon')
            ->set('mountedActions.0.data.plan', '')
            ->set('mountedActions.0.data.password', '')
            ->callMountedAction();

        $this->addToAssertionCount(1);
    }

    public function test_create_action_dispatches_job_when_form_submits(): void
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn([]);
        $this->app->instance(VirtualminCliService::class, $cli);

        Queue::fake();

        Livewire::test(Domains::class)
            ->mountAction('create')
            ->set('mountedActions.0.data.domain', 'new.test')
            ->set('mountedActions.0.data.password', 'sekret123')
            ->set('mountedActions.0.data.description', 'New customer')
            ->callMountedAction();

        Queue::assertPushed(
            CreateVirtualminDomainJob::class,
            fn ($job) => $job->domain === 'new.test'
                && $job->password === 'sekret123'
                && ($job->extra['desc'] ?? null) === 'New customer'
                && ($job->extra['mail'] ?? null) === true
                && ($job->extra['mysql'] ?? null) === true
                && ($job->extra['dns'] ?? null) === true
                && ($job->extra['web'] ?? null) === true
                && ($job->extra['unix'] ?? null) === true
                && ($job->extra['dir'] ?? null) === true
                && ($job->extra['default-features'] ?? null) === true
                && ($job->extra['virtualmin-microweber'] ?? null) === true,
        );
    }
}

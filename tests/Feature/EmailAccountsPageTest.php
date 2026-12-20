<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Filament\Clusters\Microweber\Pages\EmailAccounts;
use App\Models\User;
use App\Services\VirtualminCliService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;
use Mockery;
use Tests\TestCase;

class EmailAccountsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_email_route_requires_the_panel_login(): void
    {
        $this->assertTrue(Route::has('filament.admin.pages.email-accounts'));
        $this->get('/admin/email-accounts')->assertRedirect(route('filament.admin.auth.login'));
    }

    public function test_mount_lists_mailboxes_for_the_first_domain(): void
    {
        $this->actingAs($this->admin());
        $this->bindCli(accounts: [[
            'user' => 'info',
            'address' => 'info@a.test',
            'quota' => '1024',
            'usage' => '12',
            'real' => 'Info',
        ]], aliases: [[
            'from' => 'sales',
            'to' => 'info@a.test',
        ]]);

        Livewire::test(EmailAccounts::class)
            ->assertSet('selectedDomain', 'a.test')
            ->assertSet('accounts.0.address', 'info@a.test')
            ->assertSet('accounts.0.quota', '1024')
            ->assertSet('aliases.0.from', 'sales')
            ->assertSee('info@a.test');
    }

    public function test_create_change_and_delete_call_the_cli_service(): void
    {
        $this->actingAs($this->admin());
        $cli = $this->bindCli();
        $cli->shouldReceive('createMailUser')
            ->once()
            ->with('a.test', 'info', 'sekret123', '1024')
            ->andReturn(['status' => 'success', 'output' => 'ok', 'error' => '', 'exit_code' => 0]);
        $cli->shouldReceive('modifyMailUser')
            ->once()
            ->with('a.test', 'info', 'newpass99', null)
            ->andReturn(['status' => 'success', 'output' => 'ok', 'error' => '', 'exit_code' => 0]);
        $cli->shouldReceive('deleteMailUser')
            ->once()
            ->with('a.test', 'info')
            ->andReturn(['status' => 'success', 'output' => 'ok', 'error' => '', 'exit_code' => 0]);
        $cli->shouldReceive('createMailAlias')
            ->once()
            ->with('a.test', 'sales', 'info@a.test')
            ->andReturn(['status' => 'success', 'output' => 'ok', 'error' => '', 'exit_code' => 0]);
        $cli->shouldReceive('deleteMailAlias')
            ->once()
            ->with('a.test', 'sales')
            ->andReturn(['status' => 'success', 'output' => 'ok', 'error' => '', 'exit_code' => 0]);

        $page = Livewire::test(EmailAccounts::class);

        $page->mountAction('create_mailbox')
            ->set('mountedActions.0.data.user', 'info')
            ->set('mountedActions.0.data.password', 'sekret123')
            ->set('mountedActions.0.data.quota', '1024')
            ->callMountedAction();

        $page->call('editMailbox', 'info')
            ->set('mountedActions.0.data.password', 'newpass99')
            ->set('mountedActions.0.data.quota', '')
            ->callMountedAction();

        $page->call('deleteMailbox', 'info');

        $page->mountAction('create_alias')
            ->set('mountedActions.0.data.from', 'sales')
            ->set('mountedActions.0.data.to', 'info@a.test')
            ->callMountedAction();

        $page->call('deleteAlias', 'sales');

        $this->addToAssertionCount(1);
    }

    public function test_quota_can_change_without_a_new_password(): void
    {
        $this->actingAs($this->admin());
        $cli = $this->bindCli();
        $cli->shouldReceive('modifyMailUser')
            ->once()
            ->with('a.test', 'info', null, '4096')
            ->andReturn(['status' => 'success', 'output' => 'ok', 'error' => '', 'exit_code' => 0]);

        Livewire::test(EmailAccounts::class)
            ->call('editMailbox', 'info')
            ->set('mountedActions.0.data.password', '')
            ->set('mountedActions.0.data.quota', '4096')
            ->callMountedAction();

        $this->addToAssertionCount(1);
    }

    public function test_a_domain_outside_the_virtualmin_list_is_rejected(): void
    {
        $this->actingAs($this->admin());
        $cli = $this->bindCli();
        $cli->shouldReceive('deleteMailUser')->never();

        Livewire::test(EmailAccounts::class)
            ->set('selectedDomain', 'evil.test')
            ->assertSet('selectedDomain', null)
            ->assertSet('loadError', 'That domain is not on this server.')
            ->call('deleteMailbox', 'info');
    }

    private function bindCli(array $accounts = [], array $aliases = []): VirtualminCliService
    {
        $cli = Mockery::mock(VirtualminCliService::class);
        $cli->shouldReceive('listDomains')->andReturn(['a.test', 'b.test']);
        $cli->shouldReceive('listMailUsers')->andReturn($accounts);
        $cli->shouldReceive('listMailAliases')->andReturn($aliases);
        $this->app->instance(VirtualminCliService::class, $cli);

        return $cli;
    }

    private function admin(): User
    {
        return User::create([
            'name' => 'admin',
            'email' => 'admin+'.bin2hex(random_bytes(4)).'@test',
            'password' => bcrypt('secret'),
        ]);
    }
}

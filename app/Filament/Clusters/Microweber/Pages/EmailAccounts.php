<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Services\VirtualminCliService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use InvalidArgumentException;
use Throwable;
use UnitEnum;

/**
 * Mailboxes and aliases for one Virtualmin domain.
 * Every CLI call goes through VirtualminCliService, which builds
 * argv and escapes each argument. User input is validated before
 * that call and is never concatenated into a shell string.
 */
class EmailAccounts extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-envelope';

    protected static string|UnitEnum|null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Email accounts';

    protected static ?string $title = 'Email accounts';

    protected static ?int $navigationSort = 26;

    protected string $view = 'filament.clusters.microweber.pages.email-accounts';

    /**
     * @var array<int, string>
     */
    public array $domains = [];

    public ?string $selectedDomain = null;

    /**
     * @var array<int, array{user: string, address: string, quota: string, usage: string, real: string}>
     */
    public array $accounts = [];

    /**
     * @var array<int, array{from: string, to: string}>
     */
    public array $aliases = [];

    public ?string $loadError = null;

    public ?string $editingUser = null;

    public function mount(VirtualminCliService $virtualmin): void
    {
        $this->refreshDomains($virtualmin);
    }

    public function updatedSelectedDomain(): void
    {
        if ($this->selectedDomain !== null && $this->selectedDomain !== '' && ! in_array($this->selectedDomain, $this->domains, true)) {
            $this->selectedDomain = null;
            $this->accounts = [];
            $this->aliases = [];
            $this->loadError = 'That domain is not on this server.';

            return;
        }
        $this->loadMail();
    }

    public function refreshDomains(?VirtualminCliService $virtualmin = null): void
    {
        $virtualmin ??= app(VirtualminCliService::class);
        try {
            $this->domains = $virtualmin->listDomains();
        } catch (Throwable $e) {
            $this->domains = [];
            $this->loadError = $e->getMessage();
        }
        if ($this->selectedDomain === null || ! in_array($this->selectedDomain, $this->domains, true)) {
            $this->selectedDomain = $this->domains[0] ?? null;
        }
        $this->loadMail();
    }

    public function editMailbox(string $user): void
    {
        $this->editingUser = $user;
        $this->mountAction('change_password');
    }

    public function deleteMailbox(string $user): void
    {
        $domain = $this->requireDomain();
        if ($domain === null) {
            return;
        }
        $this->runMail(
            fn (VirtualminCliService $cli) => $cli->deleteMailUser($domain, $user),
            'Mailbox deleted',
        );
    }

    public function deleteAlias(string $from): void
    {
        $domain = $this->requireDomain();
        if ($domain === null) {
            return;
        }
        $this->runMail(
            fn (VirtualminCliService $cli) => $cli->deleteMailAlias($domain, $from),
            'Alias deleted',
        );
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label('Refresh')
                ->color('gray')
                ->icon('heroicon-o-arrow-path')
                ->action(fn () => $this->refreshDomains()),
            Action::make('create_mailbox')
                ->label('Create mailbox')
                ->color('primary')
                ->icon('heroicon-o-plus')
                ->visible(fn (): bool => $this->selectedDomain !== null)
                ->modalHeading(fn (): string => 'Create mailbox on '.($this->selectedDomain ?? ''))
                ->modalDescription('Creates a mail-only user (shell /dev/null, no FTP). Quota is in KB blocks, the unit Virtualmin\'s --quota flag uses.')
                ->schema([
                    TextInput::make('user')
                        ->label('Mailbox name')
                        ->required()
                        ->regex('/^[A-Za-z0-9][A-Za-z0-9._-]{0,31}$/')
                        ->helperText('Local part only. Letters, digits, dot, underscore, hyphen.'),
                    TextInput::make('password')
                        ->label('Password')
                        ->password()
                        ->required()
                        ->minLength(8)
                        ->maxLength(128),
                    TextInput::make('quota')
                        ->label('Quota')
                        ->placeholder('UNLIMITED')
                        ->rules(['nullable', 'regex:/^(?:|UNLIMITED|[0-9]{1,12})$/'])
                        ->helperText('KB blocks, or UNLIMITED. Leave blank to accept Virtualmin\'s default.'),
                ])
                ->action(function (array $data): void {
                    $domain = $this->requireDomain();
                    if ($domain === null) {
                        return;
                    }
                    $quota = trim((string) ($data['quota'] ?? ''));
                    $this->runMail(
                        fn (VirtualminCliService $cli) => $cli->createMailUser(
                            $domain,
                            (string) $data['user'],
                            (string) $data['password'],
                            $quota === '' ? null : $quota,
                        ),
                        'Mailbox created',
                    );
                }),
            Action::make('change_password')
                ->label('Change password')
                ->color('gray')
                ->icon('heroicon-o-key')
                ->extraAttributes(['class' => 'sr-only'])
                ->visible(fn (): bool => $this->editingUser !== null)
                ->modalHeading(fn (): string => 'Change '.($this->editingUser ?? 'mailbox'))
                ->modalDescription('Leave a field blank to keep it. Quota is KB blocks or UNLIMITED.')
                ->schema([
                    TextInput::make('password')
                        ->label('New password')
                        ->password()
                        ->rules(['nullable'])
                        ->helperText('Leave blank to keep the current password. 8 to 128 characters when set.'),
                    TextInput::make('quota')
                        ->label('Quota')
                        ->rules(['nullable', 'regex:/^(?:|UNLIMITED|[0-9]{1,12})$/'])
                        ->helperText('KB blocks, or UNLIMITED.'),
                ])
                ->action(function (array $data): void {
                    $domain = $this->requireDomain();
                    $user = $this->editingUser;
                    if ($domain === null || $user === null) {
                        return;
                    }
                    $password = (string) ($data['password'] ?? '');
                    $quota = trim((string) ($data['quota'] ?? ''));
                    $this->runMail(
                        fn (VirtualminCliService $cli) => $cli->modifyMailUser(
                            $domain,
                            $user,
                            $password === '' ? null : $password,
                            $quota === '' ? null : $quota,
                        ),
                        'Mailbox updated',
                    );
                }),
            Action::make('create_alias')
                ->label('Create alias')
                ->color('gray')
                ->icon('heroicon-o-at-symbol')
                ->visible(fn (): bool => $this->selectedDomain !== null)
                ->schema([
                    TextInput::make('from')
                        ->label('Alias')
                        ->required()
                        ->helperText('Local part, or * for the catch-all.'),
                    TextInput::make('to')
                        ->label('Deliver to')
                        ->required()
                        ->email()
                        ->helperText('Full destination address.'),
                ])
                ->action(function (array $data): void {
                    $domain = $this->requireDomain();
                    if ($domain === null) {
                        return;
                    }
                    $this->runMail(
                        fn (VirtualminCliService $cli) => $cli->createMailAlias(
                            $domain,
                            (string) $data['from'],
                            (string) $data['to'],
                        ),
                        'Alias created',
                    );
                }),
        ];
    }

    protected function requireDomain(): ?string
    {
        $domain = $this->selectedDomain;
        if ($domain === null || ! in_array($domain, $this->domains, true)) {
            Notification::make()
                ->title('Pick a domain first')
                ->danger()
                ->send();

            return null;
        }

        return $domain;
    }

    /**
     * @param  callable(VirtualminCliService): array<string, mixed>  $run
     */
    protected function runMail(callable $run, string $successTitle): void
    {
        try {
            $result = $run(app(VirtualminCliService::class));
        } catch (InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        } catch (Throwable $e) {
            Notification::make()->title('Virtualmin call failed')->body($e->getMessage())->danger()->send();

            return;
        }

        if (($result['status'] ?? null) !== 'success') {
            $detail = trim((string) ($result['error'] ?? $result['output'] ?? 'unknown error'));
            Notification::make()
                ->title('Virtualmin rejected the change')
                ->body($detail !== '' ? $detail : 'The command failed.')
                ->danger()
                ->send();
            $this->loadMail();

            return;
        }

        Notification::make()->title($successTitle)->success()->send();
        $this->loadMail();
    }

    protected function loadMail(): void
    {
        $this->accounts = [];
        $this->aliases = [];
        $domain = $this->selectedDomain;
        if ($domain === null || $domain === '') {
            return;
        }
        try {
            $cli = app(VirtualminCliService::class);
            $this->accounts = $cli->listMailUsers($domain);
            $this->aliases = $cli->listMailAliases($domain);
            $this->loadError = null;
        } catch (Throwable $e) {
            $this->loadError = $e->getMessage();
        }
    }
}

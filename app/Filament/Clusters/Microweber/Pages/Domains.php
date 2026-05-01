<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Jobs\CreateVirtualminDomainJob;
use App\Jobs\DeleteVirtualminDomainJob;
use App\Models\MicroweberInstallation;
use App\Services\VirtualminCliService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Throwable;
use UnitEnum;

/**
 * Virtualmin Domains — Filament landing page with per-domain
 * management actions.
 *
 * Lists every domain `virtualmin list-domains` returns and
 * cross-references with `microweber_installations`. Operators
 * can:
 *
 *   - Create a new Virtualmin domain (header action) — dispatches
 *     CreateVirtualminDomainJob so the FPM-restart-mid-create
 *     race doesn't 502 the request
 *   - Disable / Enable any domain (per-row, sync — these CLI
 *     calls don't trigger an FPM restart)
 *   - Delete any domain (per-row, queued — same FPM-restart
 *     reason as Create)
 *
 * The heavy lifting lives in VirtualminCliService and the
 * Create/Delete jobs. After each action this page refreshes
 * its `$rows` so the table reflects the new state.
 *
 * Brings the operator-facing domain CRUD over from PhyrePanel's
 * "Hosting Subscriptions" surface — same workflow, but via
 * Virtualmin's CLI instead of PhyrePanel's bespoke pipeline.
 */
class Domains extends Page implements HasForms
{
    use InteractsWithForms;

    /**
     * Possible per-domain status values surfaced in the table.
     */
    public const STATUS_INSTALLED = 'installed';

    public const STATUS_DISABLED = 'disabled';

    public const STATUS_ERROR = 'error';

    public const STATUS_NONE = 'none';

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-globe-alt';

    protected static string|UnitEnum|null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Virtualmin Domains';

    protected static ?string $title = 'Virtualmin Domains';

    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.clusters.microweber.pages.domains';

    /**
     * Rows handed to the blade view. Re-populated on mount AND
     * after every action that mutates Virtualmin state.
     *
     * @var array<int, array{domain: string, status: string, installation: ?MicroweberInstallation}>
     */
    public array $rows = [];

    /** Form state for the Create-domain modal. */
    public ?array $createData = [];

    /**
     * The domain currently being edited via the "Change" modal.
     * Set by the per-row Edit button (`editDomain($d)`) so the
     * `change` header action's form knows which domain to PATCH.
     */
    public ?string $editingDomain = null;

    public function mount(VirtualminCliService $virtualmin): void
    {
        $this->refreshRows($virtualmin);
    }

    /**
     * Re-shell out to virtualmin list-domains and rebuild $rows.
     * Called from action handlers post-mutation so the table
     * reflects reality without a full page reload.
     */
    protected function refreshRows(?VirtualminCliService $virtualmin = null): void
    {
        $virtualmin ??= app(VirtualminCliService::class);
        $domains = $virtualmin->listDomains();

        $installations = MicroweberInstallation::query()
            ->whereIn('domain_name', $domains)
            ->get()
            ->keyBy('domain_name');

        $rows = [];
        foreach ($domains as $domain) {
            $installation = $installations->get($domain);
            $rows[] = [
                'domain' => $domain,
                'status' => $this->resolveStatus($installation),
                'installation' => $installation,
            ];
        }

        $this->rows = $rows;
    }

    protected function resolveStatus(?MicroweberInstallation $installation): string
    {
        if ($installation === null) {
            return self::STATUS_NONE;
        }

        return match ($installation->status) {
            MicroweberInstallation::STATUS_ACTIVE => self::STATUS_INSTALLED,
            MicroweberInstallation::STATUS_DISABLED => self::STATUS_DISABLED,
            MicroweberInstallation::STATUS_ERROR => self::STATUS_ERROR,
            default => self::STATUS_NONE,
        };
    }

    // ----------------------------------------------------------------
    // Header actions — Create domain
    // ----------------------------------------------------------------

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label('Refresh')
                ->color('gray')
                ->icon('heroicon-o-arrow-path')
                ->action(fn () => $this->refreshRows()),

            Action::make('create')
                ->label('Create domain')
                ->color('primary')
                ->icon('heroicon-o-plus')
                ->modalHeading('Create a Virtualmin domain')
                ->modalDescription('Dispatches CreateVirtualminDomainJob — the create runs on the queue worker so the system-wide php-fpm restart Virtualmin triggers does not 502 your request.')
                ->modalSubmitActionLabel('Queue create')
                ->fillForm(fn () => ['domain' => '', 'password' => '', 'description' => ''])
                ->schema([
                    TextInput::make('domain')
                        ->label('Domain name')
                        ->placeholder('site.example.com')
                        ->required()
                        ->regex('/^[A-Za-z0-9.\-]+$/')
                        ->helperText('Fully-qualified. Letters, digits, dots, hyphens only.'),
                    TextInput::make('password')
                        ->label('Initial Unix password')
                        ->password()
                        ->required()
                        ->minLength(8),
                    TextInput::make('description')
                        ->label('Description (optional)')
                        ->maxLength(255),
                ])
                ->action(function (array $data): void {
                    $extra = [
                        'mail' => true,
                        'mysql' => true,
                        'dns' => true,
                        'web' => true,
                        'unix' => true,
                        'dir' => true,
                        'default-features' => true,
                        'virtualmin-microweber' => true,
                    ];
                    $desc = trim((string) ($data['description'] ?? ''));
                    if ($desc !== '') {
                        $extra['desc'] = $desc;
                    }
                    CreateVirtualminDomainJob::dispatch(
                        (string) $data['domain'],
                        (string) $data['password'],
                        $extra,
                    );
                    Notification::make()
                        ->title("Create queued for {$data['domain']}")
                        ->body('A queue worker will run virtualmin create-domain (~30-60s). The row will appear in the table after the dashboard webhook fires.')
                        ->success()
                        ->send();
                    // No refresh — the row appears once the webhook
                    // controller upserts the installation, which we
                    // can pick up on the operator's next "Refresh"
                    // click.
                }),

            // Change-domain modal. The per-row Change button calls
            // `editDomain($d)`, which sets $editingDomain and mounts
            // this action — fillForm reads the property to pre-fill
            // the form from the live virtualmin record. The action
            // also appears as a header button so the operator can
            // re-open the modal for the last-clicked domain without
            // re-clicking the row button.
            Action::make('change')
                ->label('Change selected domain')
                ->color('gray')
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => $this->editingDomain !== null)
                ->modalHeading(fn (): string => 'Change '.($this->editingDomain ?? 'domain'))
                ->modalDescription('Updates description / plan / password via virtualmin modify-domain. Synchronous — modify-domain does not restart php-fpm. Leave fields blank to skip them.')
                ->modalSubmitActionLabel('Apply changes')
                ->fillForm(function (): array {
                    $domain = $this->editingDomain;
                    if ($domain === null) {
                        return ['description' => '', 'plan' => '', 'password' => ''];
                    }
                    try {
                        $info = app(VirtualminCliService::class)->getDomain($domain);
                    } catch (Throwable $e) {
                        $info = null;
                    }
                    // virtualmin list-domains --json wraps single
                    // values in a 1-elt array — flatten for the form.
                    $values = is_array($info) ? ($info['values'] ?? $info) : [];
                    $desc = $values['description'] ?? $values['desc'] ?? '';
                    $plan = $values['plan'] ?? '';
                    if (is_array($desc)) {
                        $desc = $desc[0] ?? '';
                    }
                    if (is_array($plan)) {
                        $plan = $plan[0] ?? '';
                    }

                    return [
                        'description' => (string) $desc,
                        'plan' => (string) $plan,
                        'password' => '',
                    ];
                })
                ->schema([
                    TextInput::make('description')
                        ->label('Description')
                        ->maxLength(255)
                        ->helperText('Virtualmin --desc field. Cannot contain ":".'),
                    TextInput::make('plan')
                        ->label('Plan')
                        ->maxLength(128)
                        ->helperText('Virtualmin plan name (must already exist). Leave blank to skip.'),
                    TextInput::make('password')
                        ->label('New Unix password')
                        ->password()
                        ->minLength(8)
                        ->helperText('Resets the domain user\'s password. Leave blank to skip.'),
                ])
                ->action(function (array $data): void {
                    $domain = $this->editingDomain;
                    if ($domain === null) {
                        Notification::make()
                            ->title('No domain selected')
                            ->danger()
                            ->send();

                        return;
                    }

                    $changes = [];
                    foreach (['description' => 'desc', 'plan' => 'plan', 'password' => 'pass'] as $field => $cli) {
                        $value = trim((string) ($data[$field] ?? ''));
                        if ($value !== '') {
                            $changes[$cli] = $value;
                        }
                    }

                    if ($changes === []) {
                        Notification::make()
                            ->title('Nothing to change')
                            ->body('Fill at least one field.')
                            ->warning()
                            ->send();

                        return;
                    }

                    $this->callCli(
                        $domain,
                        label: 'modify',
                        run: fn () => app(VirtualminCliService::class)->modifyDomain($domain, $changes),
                    );
                }),
        ];
    }

    /**
     * Per-row "Change" button hook. Records which domain is being
     * edited and opens the `change` modal action.
     */
    public function editDomain(string $domain): void
    {
        $this->editingDomain = $domain;
        $this->mountAction('change');
    }

    // ----------------------------------------------------------------
    // Per-row Livewire methods (called from the Blade buttons)
    // ----------------------------------------------------------------

    public function disableDomain(string $domain, VirtualminCliService $virtualmin): void
    {
        $this->callCli(
            $domain,
            label: 'disable',
            run: fn () => $virtualmin->disableDomain($domain, 'Disabled from dashboard'),
        );
    }

    /**
     * Per-row "Generate DKIM" — re-issues the DKIM signing key
     * for one domain (also auto-runs after every CreateVirtualminDomainJob,
     * so this row action is for re-issuing on existing domains
     * or recovering from a server-wide DKIM that was off when the
     * domain was created).
     *
     * Idempotent — virtualmin updates the DNS records on each
     * call. Synchronous because modify-mail doesn't trigger an
     * fpm restart; operator gets immediate feedback.
     */
    public function generateDkim(string $domain, VirtualminCliService $virtualmin): void
    {
        $this->callCli(
            $domain,
            label: 'DKIM generate',
            run: fn () => $virtualmin->generateDkimKey($domain),
        );
    }

    public function enableDomain(string $domain, VirtualminCliService $virtualmin): void
    {
        $this->callCli(
            $domain,
            label: 'enable',
            run: fn () => $virtualmin->enableDomain($domain),
        );
    }

    /**
     * Delete is queued (FPM restart hazard) — fire-and-watch via
     * the queue worker. The dashboard row will disappear once the
     * deleted webhook fires.
     */
    public function deleteDomain(string $domain): void
    {
        DeleteVirtualminDomainJob::dispatch($domain);
        Notification::make()
            ->title("Delete queued for {$domain}")
            ->body('A queue worker will run virtualmin delete-domain (~30-60s). The row will disappear after the deleted webhook fires; click Refresh in a minute.')
            ->success()
            ->send();
    }

    /**
     * Run a synchronous Virtualmin CLI call and surface the
     * outcome as a Notification. Refresh the table so the new
     * status is visible.
     */
    protected function callCli(string $domain, string $label, callable $run): void
    {
        try {
            $result = $run();
        } catch (Throwable $e) {
            Notification::make()
                ->title("{$label} failed for {$domain}")
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $status = (string) ($result['status'] ?? 'error');
        if ($status !== 'success') {
            $msg = trim((string) ($result['error'] ?? '')) ?: trim((string) ($result['output'] ?? '')) ?: 'unknown';
            Notification::make()
                ->title("{$label} failed for {$domain}")
                ->body($msg)
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title("{$label}d {$domain}")
            ->success()
            ->send();

        $this->refreshRows();
    }
}

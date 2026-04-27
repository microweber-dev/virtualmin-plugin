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
use Filament\Schemas\Schema;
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
    public const STATUS_DISABLED  = 'disabled';
    public const STATUS_ERROR     = 'error';
    public const STATUS_NONE      = 'none';

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-globe-alt';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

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
                'domain'       => $domain,
                'status'       => $this->resolveStatus($installation),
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
            MicroweberInstallation::STATUS_ACTIVE   => self::STATUS_INSTALLED,
            MicroweberInstallation::STATUS_DISABLED => self::STATUS_DISABLED,
            MicroweberInstallation::STATUS_ERROR    => self::STATUS_ERROR,
            default                                 => self::STATUS_NONE,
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
                    $extra = [];
                    $desc  = trim((string) ($data['description'] ?? ''));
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
        ];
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

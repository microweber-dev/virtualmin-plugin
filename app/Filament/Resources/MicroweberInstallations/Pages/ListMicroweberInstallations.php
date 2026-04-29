<?php

declare(strict_types=1);

namespace App\Filament\Resources\MicroweberInstallations\Pages;

use App\Filament\Resources\MicroweberInstallations\MicroweberInstallationResource;
use App\Jobs\DeleteVirtualminDomainJob;
use App\Jobs\RunInstallationCommands;
use App\Models\MicroweberInstallation;
use App\Services\InstallationEnvFile;
use App\Services\InstallationVersion;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Artisan;

class ListMicroweberInstallations extends ListRecords
{
    protected static string $resource = MicroweberInstallationResource::class;

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('domain_name')
                    ->label('Domain')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('system_username')
                    ->label('Unix user')
                    ->searchable(),
                BadgeColumn::make('status')
                    ->colors([
                        'success' => MicroweberInstallation::STATUS_ACTIVE,
                        'warning' => MicroweberInstallation::STATUS_DISABLED,
                        'danger'  => MicroweberInstallation::STATUS_ERROR,
                    ]),
                TextColumn::make('installation_type')
                    ->label('Type')
                    ->sortable(),
                TextColumn::make('language')
                    ->label('Lang'),
                TextColumn::make('app_version')
                    ->label('Version')
                    ->state(static fn (MicroweberInstallation $record): string =>
                        InstallationVersion::read($record) ?? '—',
                    )
                    ->description(static function (MicroweberInstallation $record): ?string {
                        return InstallationVersion::hasUpdateAvailable($record)
                            ? 'update available → ' . (InstallationVersion::readShared() ?? '?')
                            : null;
                    })
                    ->color(static fn (MicroweberInstallation $record): ?string =>
                        InstallationVersion::hasUpdateAvailable($record) ? 'warning' : null,
                    )
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->dateTime('Y-m-d H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    MicroweberInstallation::STATUS_ACTIVE   => 'Active',
                    MicroweberInstallation::STATUS_DISABLED => 'Disabled',
                    MicroweberInstallation::STATUS_ERROR    => 'Error',
                ]),
                SelectFilter::make('installation_type')->options([
                    MicroweberInstallation::TYPE_SYMLINK    => 'Symlink',
                    MicroweberInstallation::TYPE_STANDALONE => 'Standalone',
                ]),
            ])
            ->recordActions([
                $this->reinstallAction(),
                $this->updateAction(),
                $this->runCommandAction(),
                $this->editEnvAction(),
                $this->deleteAction(),
            ])
            ->defaultSort('created_at', 'desc');
    }

    /**
     * Per-row "Reinstall (update to latest)" action — runs the
     * vendor `MicroweberReinstaller` against one installation,
     * which refreshes the per-domain tree from the shared
     * `/usr/share/microweber/latest`. Same path PhyrePanel had
     * for "update Microweber" on the InstallationResource.
     *
     * Wraps the existing `microweber:reinstall-installations
     * --installation=<id>` artisan command via Artisan::queue
     * so the work runs on the supervisor worker (the operator's
     * request returns instantly, progress visible under
     * Microweber → Queue Jobs).
     *
     * The task description "version select" maps to picking the
     * release channel (stable/dev) on the Versions page, which
     * controls what `/usr/share/microweber/latest` gets refreshed
     * to via `microweber:download`. Per-install version pinning
     * (different installs running different MW versions) is NOT
     * supported by the shared-tree symlink model — operators
     * wanting that should use installation_type=standalone.
     */
    protected function reinstallAction(): Action
    {
        return Action::make('reinstall')
            ->label('Update installation')
            ->icon('heroicon-o-arrow-up-circle')
            ->color('warning')
            ->requiresConfirmation()
            ->modalHeading(fn (MicroweberInstallation $record) =>
                'Update ' . $record->domain_name . ' to ' . (InstallationVersion::readShared() ?? '?')
            )
            ->modalDescription(fn (MicroweberInstallation $record): string =>
                'Re-runs the MicroweberReinstaller against this install only — refreshes its symlinks/files from /usr/share/microweber/latest. Current: ' .
                (InstallationVersion::read($record) ?? '—') .
                ' → Shared: ' . (InstallationVersion::readShared() ?? '?') . '.',
            )
            ->modalSubmitActionLabel('Yes, reinstall this domain')
            ->action(function (MicroweberInstallation $record): void {
                Artisan::queue('microweber:reinstall-installations', [
                    '--installation' => $record->id,
                ]);
                Notification::make()
                    ->title("Reinstall queued for {$record->domain_name}")
                    ->body('Watch progress under Microweber → Queue Jobs.')
                    ->success()
                    ->send();
            });
    }

    /**
     * Per-row "Update installation" action — re-runs the standard
     * post-MW-core-update sequence against ONE installation:
     * cache:clear → microweber:vendor-assets-symlink →
     * microweber:reload-database. PhyrePanel offered the same set
     * via its bulk Utilities page; this brings it down to per-row
     * granularity so an operator can refresh one site without
     * touching the others.
     *
     * Each command is its own queued job so a hang in one doesn't
     * block the next, and each surfaces in jobs / failed_jobs so
     * the existing QueueJob resource gives full visibility.
     */
    protected function updateAction(): Action
    {
        return Action::make('update')
            ->label('Update')
            ->icon('heroicon-o-arrow-path')
            ->color('primary')
            ->requiresConfirmation()
            ->modalHeading(fn (MicroweberInstallation $record) => "Update {$record->domain_name}?")
            ->modalDescription('Queues the standard post-update sequence: cache:clear, microweber:vendor-assets-symlink, microweber:reload-database. Each runs as a separate queue job against this installation only.')
            ->modalSubmitActionLabel('Yes, update')
            ->action(function (MicroweberInstallation $record): void {
                foreach (self::POST_UPDATE_COMMANDS as $cmd) {
                    RunInstallationCommands::dispatch($cmd, $record->id);
                }
                Notification::make()
                    ->title("Update queued for {$record->domain_name}")
                    ->body(count(self::POST_UPDATE_COMMANDS) . ' jobs dispatched. Watch progress under Microweber → Queue Jobs.')
                    ->success()
                    ->send();
            });
    }

    /**
     * Per-row "Run command" — operator picks one of the standard
     * artisan/composer commands the RunInstallationCommands job
     * recognises (or types a custom artisan command), and the job
     * runs it against THIS installation only.
     *
     * Mirrors the cluster-wide "Run a command" affordance on the
     * Utilities page but scoped to a single row.
     */
    protected function runCommandAction(): Action
    {
        $standardOptions = array_combine(
            self::AVAILABLE_COMMANDS,
            self::AVAILABLE_COMMANDS,
        );

        return Action::make('runCommand')
            ->label('Run command')
            ->icon('heroicon-o-command-line')
            ->color('gray')
            ->modalHeading(fn (MicroweberInstallation $record) => "Run a command on {$record->domain_name}")
            ->modalSubmitActionLabel('Queue it')
            ->modalWidth('lg')
            ->schema([
                Select::make('command')
                    ->label('Standard command')
                    ->options($standardOptions)
                    ->placeholder('Pick one — or type a custom artisan command below'),
                TextInput::make('custom')
                    ->label('Custom artisan command')
                    ->placeholder('e.g. queue:retry all')
                    ->helperText('If set, this overrides the dropdown. Runs as `php artisan <custom>` under sudo -u <domain-user>.'),
            ])
            ->action(function (MicroweberInstallation $record, array $data): void {
                $cmd = trim((string) ($data['custom'] ?? '')) ?: trim((string) ($data['command'] ?? ''));
                if ($cmd === '') {
                    Notification::make()
                        ->title('No command supplied')
                        ->body('Pick a standard command or type a custom one.')
                        ->warning()
                        ->send();
                    return;
                }

                RunInstallationCommands::dispatch($cmd, $record->id);
                Notification::make()
                    ->title("Queued: {$cmd}")
                    ->body("Running against {$record->domain_name}. Watch under Microweber → Queue Jobs.")
                    ->success()
                    ->send();
            });
    }

    /**
     * Standard post-MW-core-update sequence the Update action runs.
     * Order matters: cache:clear first so subsequent commands see a
     * fresh container; vendor-assets-symlink second so newly added
     * modules surface in public/; reload-database last so any
     * migrations the new core ships ride through.
     */
    protected const POST_UPDATE_COMMANDS = [
        'cache:clear',
        'microweber:vendor-assets-symlink',
        'microweber:reload-database',
    ];

    /**
     * Commands the RunInstallationCommands job knows about. Anything
     * not in this list falls through to the artisan default branch.
     */
    protected const AVAILABLE_COMMANDS = [
        'cache:clear',
        'microweber:vendor-assets-symlink',
        'microweber:reload-database',
        'composer:dump',
        'composer:publish-assets',
    ];

    /**
     * Per-row "Edit .env" action — opens a modal with the on-disk
     * `/home/<user>/microweber/.env` contents in a textarea, lets
     * the operator edit, writes back atomically.
     */
    protected function editEnvAction(): Action
    {
        return Action::make('editEnv')
            ->label('Edit .env')
            ->icon('heroicon-o-document-text')
            ->modalHeading(fn (MicroweberInstallation $record) => "Edit .env for {$record->domain_name}")
            ->modalSubmitActionLabel('Save')
            ->modalWidth('4xl')
            ->fillForm(function (MicroweberInstallation $record): array {
                return ['contents' => InstallationEnvFile::read($record)];
            })
            ->schema([
                Textarea::make('contents')
                    ->label('.env file contents')
                    ->rows(20)
                    ->autosize(false)
                    ->extraInputAttributes(['style' => 'font-family: monospace;'])
                    ->required(),
            ])
            ->action(function (MicroweberInstallation $record, array $data): void {
                try {
                    InstallationEnvFile::write($record, (string) $data['contents']);
                    Notification::make()
                        ->title(".env saved for {$record->domain_name}")
                        ->success()
                        ->send();
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title("Failed to save .env")
                        ->body($e->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }

    /**
     * Per-row Delete — dispatches DeleteVirtualminDomainJob (queued)
     * and notifies the operator. Sync would 502 on FPM restart, same
     * problem as the API DELETE path before it became async.
     */
    protected function deleteAction(): Action
    {
        return Action::make('delete')
            ->label('Delete domain')
            ->icon('heroicon-o-trash')
            ->color('danger')
            ->requiresConfirmation()
            ->modalHeading(fn (MicroweberInstallation $record) => "Delete {$record->domain_name}?")
            ->modalDescription('This will run `virtualmin delete-domain` in a queue worker. The Virtualmin server, its files in /home, and this dashboard row will all be removed.')
            ->modalSubmitActionLabel('Yes, delete it')
            ->action(function (MicroweberInstallation $record): void {
                DeleteVirtualminDomainJob::dispatch($record->domain_name);
                Notification::make()
                    ->title("Delete queued for {$record->domain_name}")
                    ->body('A queue worker will run virtualmin delete-domain. The row will disappear once the deleted webhook fires (~30-60s).')
                    ->success()
                    ->send();
            });
    }
}

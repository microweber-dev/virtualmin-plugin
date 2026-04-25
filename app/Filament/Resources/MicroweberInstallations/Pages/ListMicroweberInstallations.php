<?php

declare(strict_types=1);

namespace App\Filament\Resources\MicroweberInstallations\Pages;

use App\Filament\Resources\MicroweberInstallations\MicroweberInstallationResource;
use App\Jobs\DeleteVirtualminDomainJob;
use App\Models\MicroweberInstallation;
use App\Services\InstallationEnvFile;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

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
                $this->editEnvAction(),
                $this->deleteAction(),
            ])
            ->defaultSort('created_at', 'desc');
    }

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

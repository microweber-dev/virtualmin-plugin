<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Jobs\UpdateTemplates;
use App\Services\SharedTreeCatalog;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use UnitEnum;

/**
 * Installed templates in the shared Microweber tree.
 * Read-only, plus the existing UpdateTemplates job as a header action.
 */
class Templates extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-swatch';

    protected static string|UnitEnum|null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Templates';

    protected static ?string $title = 'Installed templates';

    protected static ?int $navigationSort = 22;

    protected string $view = 'filament.clusters.microweber.pages.templates';

    public string $templatesRoot = '';

    /**
     * @var array<int, array{name: string, version: string, published: bool, has_thumbnail: bool, path: string}>
     */
    public array $rows = [];

    public function mount(SharedTreeCatalog $catalog): void
    {
        $this->refreshRows($catalog);
    }

    public function refreshRows(?SharedTreeCatalog $catalog = null): void
    {
        $catalog ??= app(SharedTreeCatalog::class);
        $this->templatesRoot = $catalog->templatesRoot();
        $this->rows = $catalog->templates();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label('Refresh')
                ->color('gray')
                ->icon('heroicon-o-arrow-path')
                ->action(fn () => $this->refreshRows()),
            Action::make('update_templates')
                ->label('Update templates')
                ->color('primary')
                ->icon('heroicon-o-arrow-path-rounded-square')
                ->requiresConfirmation()
                ->modalDescription('Runs the existing microweber:update-templates job. It installs the configured template repos into the shared Templates directory.')
                ->action(function (): void {
                    UpdateTemplates::dispatch();
                    Notification::make()
                        ->title('Template update dispatched')
                        ->body('Watch storage/logs/queue-worker.log. Refresh this page when it finishes.')
                        ->success()
                        ->send();
                }),
        ];
    }
}

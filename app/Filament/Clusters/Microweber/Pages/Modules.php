<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Services\SharedTreeCatalog;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use UnitEnum;

/**
 * Installed modules in the shared tree's Modules/ directory.
 */
class Modules extends Page
{
    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-puzzle-piece';

    protected static string|UnitEnum|null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Modules';

    protected static ?string $title = 'Installed modules';

    protected static ?int $navigationSort = 24;

    protected string $view = 'filament.clusters.microweber.pages.modules';

    public string $modulesRoot = '';

    /**
     * @var array<int, array{name: string, alias: string, version: string, description: string, path: string}>
     */
    public array $rows = [];

    public function mount(SharedTreeCatalog $catalog): void
    {
        $this->refreshRows($catalog);
    }

    public function refreshRows(?SharedTreeCatalog $catalog = null): void
    {
        $catalog ??= app(SharedTreeCatalog::class);
        $this->modulesRoot = $catalog->modulesRoot();
        $this->rows = $catalog->modules();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label('Refresh')
                ->color('gray')
                ->icon('heroicon-o-arrow-path')
                ->action(fn () => $this->refreshRows()),
        ];
    }
}

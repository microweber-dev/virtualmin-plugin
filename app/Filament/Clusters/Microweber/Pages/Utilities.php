<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Jobs\RunInstallationCommands;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use UnitEnum;

/**
 * Bulk maintenance commands across every Microweber install.
 *
 * Each button dispatches App\Jobs\RunInstallationCommands onto the
 * supervisor queue worker, which then runs the named artisan or
 * composer command (via `sudo -u <unix user>`) for every active
 * install. See RunInstallationCommandsTest.php for the routing
 * contract this page relies on.
 */
class Utilities extends Page
{
    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-wrench-screwdriver';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Utilities';

    protected static ?string $title = 'Bulk Utilities';

    protected static ?int $navigationSort = 60;

    protected string $view = 'filament.clusters.microweber.pages.utilities';

    protected function getHeaderActions(): array
    {
        return [
            $this->bulkAction('cache:clear',
                'Clear cache',  'success',  'heroicon-o-trash'),
            $this->bulkAction('microweber:vendor-assets-symlink',
                'Re-symlink vendor assets',  'info',    'heroicon-o-link'),
            $this->bulkAction('microweber:reload-database',
                'Reload database', 'warning', 'heroicon-o-arrow-path'),
            $this->bulkAction('composer:dump',
                'Composer dump-autoload', 'gray',  'heroicon-o-archive-box'),
            $this->bulkAction('composer:publish-assets',
                'Composer publish-assets', 'gray',  'heroicon-o-paper-airplane'),
        ];
    }

    protected function bulkAction(string $command, string $label, string $color, string $icon): Action
    {
        return Action::make(str_replace([':', '-'], '_', $command))
            ->label($label)
            ->color($color)
            ->icon($icon)
            ->requiresConfirmation()
            ->action(function () use ($command, $label) {
                RunInstallationCommands::dispatch($command);
                Notification::make()
                    ->title($label . ' dispatched')
                    ->body('Watch storage/logs/queue-worker.log for per-install progress.')
                    ->success()
                    ->send();
            });
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Jobs\DownloadMicroweber;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Artisan;
use UnitEnum;

/**
 * Manage the shared Microweber tree (default
 * /usr/share/microweber/latest). Per-domain installs symlink into
 * this tree, so refreshing it propagates to every install on the
 * next reinstall pass.
 */
class Versions extends Page
{
    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-arrow-down-tray';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Versions';

    protected static ?string $title = 'Shared Microweber Tree';

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.clusters.microweber.pages.versions';

    public ?string $sharedPath = null;
    public ?string $sharedVersion = null;

    public function mount(): void
    {
        $this->sharedPath = (string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest');

        foreach (['version.txt', 'VERSION', 'src/version.txt'] as $candidate) {
            $f = rtrim($this->sharedPath, '/') . '/' . $candidate;
            if (is_file($f)) {
                $this->sharedVersion = trim((string) @file_get_contents($f));
                break;
            }
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('download')
                ->label('Download / update shared tree')
                ->color('primary')
                ->icon('heroicon-o-arrow-down-tray')
                ->requiresConfirmation()
                ->action(function () {
                    DownloadMicroweber::dispatch();
                    Notification::make()
                        ->title('microweber:download dispatched')
                        ->body('Watch storage/logs/queue-worker.log for progress.')
                        ->success()
                        ->send();
                }),
            Action::make('reinstall')
                ->label('Reapply to existing installs')
                ->color('info')
                ->icon('heroicon-o-arrow-path')
                ->requiresConfirmation()
                ->action(function () {
                    Artisan::queue('microweber:reinstall-installations');
                    Notification::make()
                        ->title('microweber:reinstall-installations queued')
                        ->success()
                        ->send();
                }),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Jobs\DownloadMicroweber;
use App\Jobs\UpdateAll;
use App\Jobs\UpdateTemplates;
use App\Models\Setting;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Artisan;
use UnitEnum;

/**
 * Manage the shared Microweber tree (default
 * /usr/share/microweber/latest). Per-domain installs symlink into
 * this tree, so refreshing it propagates to every install on the
 * next reinstall pass.
 *
 * The release-source selector chooses between the upstream
 * `stable` and `dev` channels (the only two values vendor
 * `MicroweberDownloader::setReleaseSource()` accepts). The
 * selection is persisted as `Setting('microweber.release_source')`
 * so it survives across sessions and is the source of truth the
 * `microweber:download` job reads when no constructor arg is
 * passed.
 */
class Versions extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrow-down-tray';

    protected static string|UnitEnum|null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Versions';

    protected static ?string $title = 'Shared Microweber Tree';

    protected static ?int $navigationSort = 30;

    protected string $view = 'filament.clusters.microweber.pages.versions';

    public ?string $sharedPath = null;

    public ?string $sharedVersion = null;

    public ?array $data = [];

    public const RELEASE_OPTIONS = [
        DownloadMicroweber::RELEASE_STABLE => 'Stable (recommended for production)',
        DownloadMicroweber::RELEASE_DEV => 'Dev (latest pre-release — for testing)',
    ];

    public function mount(): void
    {
        $this->sharedPath = (string) config('virtualmin.shared_mw_path', '/usr/share/microweber/latest');

        foreach (['version.txt', 'VERSION', 'src/version.txt'] as $candidate) {
            $f = rtrim($this->sharedPath, '/').'/'.$candidate;
            if (is_file($f)) {
                $this->sharedVersion = trim((string) @file_get_contents($f));
                break;
            }
        }

        $this->form->fill([
            'release_source' => Setting::get(
                'microweber.release_source',
                DownloadMicroweber::RELEASE_STABLE,
            ),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Select::make('release_source')
                    ->label('Release channel')
                    ->options(self::RELEASE_OPTIONS)
                    ->required()
                    ->helperText('Saved with the release channel. The next Download shared tree run and `php artisan microweber:download` both use this choice.'),
            ]);
    }

    public function saveReleaseSource(): void
    {
        $state = $this->form->getState();
        $value = (string) ($state['release_source'] ?? DownloadMicroweber::RELEASE_STABLE);

        if (! array_key_exists($value, self::RELEASE_OPTIONS)) {
            Notification::make()
                ->title('Invalid release source')
                ->body("Expected 'stable' or 'dev', got: {$value}")
                ->danger()
                ->send();

            return;
        }

        Setting::set('microweber.release_source', $value);

        Notification::make()
            ->title('Release channel saved')
            ->body("Future `microweber:download` runs will use the {$value} channel.")
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save_release_source')
                ->label('Save release channel')
                ->color('gray')
                ->icon('heroicon-o-check')
                ->action('saveReleaseSource'),
            Action::make('update_all')
                ->label('Update everything')
                ->color('primary')
                ->icon('heroicon-o-arrow-path-rounded-square')
                ->requiresConfirmation()
                ->modalDescription(fn () => 'Update + build ALL templates and the core branch ('.(trim((string) config('virtualmin.mw_release_branch', '')) ?: 'filament-5').'), then reapply to every existing install. Runs template refresh → core pull + composer + npm build + publish, in that order. Long-running; watch storage/logs/queue-worker.log.')
                ->action(function () {
                    UpdateAll::dispatch();
                    Notification::make()
                        ->title('microweber:update dispatched')
                        ->body('Updating + building all templates and the core branch. Watch storage/logs/queue-worker.log for progress.')
                        ->success()
                        ->send();
                }),
            Action::make('download')
                ->label('Download shared tree')
                ->color('gray')
                ->icon('heroicon-o-arrow-down-tray')
                ->requiresConfirmation()
                ->modalDescription(fn () => 'Will download the '.Setting::get('microweber.release_source', DownloadMicroweber::RELEASE_STABLE).' channel into '.$this->sharedPath.'. Existing files are overwritten.')
                ->action(function () {
                    DownloadMicroweber::dispatch();
                    Notification::make()
                        ->title('microweber:download dispatched')
                        ->body('Watch storage/logs/queue-worker.log for progress.')
                        ->success()
                        ->send();
                }),
            Action::make('update_templates')
                ->label('Update templates')
                ->color('gray')
                ->icon('heroicon-o-swatch')
                ->requiresConfirmation()
                ->modalDescription(fn () => 'Install/update '.count((array) config('virtualmin.templates', [])).' self-contained template repos (github.com/'.config('virtualmin.templates_org').'/<Name>-'.config('virtualmin.templates_channel').') into '.$this->sharedPath.'/Templates, then reapply to existing installs. Edit the list in config/virtualmin.php (templates).')
                ->action(function () {
                    UpdateTemplates::dispatch();
                    Notification::make()
                        ->title('Template update dispatched')
                        ->body('Installing/updating '.count((array) config('virtualmin.templates', [])).' templates. Watch storage/logs/queue-worker.log.')
                        ->success()
                        ->send();
                }),
            Action::make('reinstall')
                ->label('Reapply to existing installs')
                ->color('gray')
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

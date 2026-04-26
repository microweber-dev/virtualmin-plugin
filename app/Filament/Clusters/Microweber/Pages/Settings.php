<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Models\Setting;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * Microweber → Settings — operator-tunable defaults that the
 * `MicroweberInstallationService` consults when the Virtualmin
 * webhook payload doesn't supply explicit values.
 *
 * The form's three current fields (install_type, db_driver,
 * language) shadow the same-named keys in `config/virtualmin.php`.
 * Edits land in the `microweber_settings` table; the
 * `MicroweberSettingsServiceProvider` boots after the config repo
 * and merges the override into config so existing
 * `config('virtualmin.default_*')` consumers transparently see
 * the new value on the next request.
 *
 * Saving here does NOT retroactively rewrite existing installs —
 * those are already committed to the values that were in effect
 * at the time of their `installed` webhook. The Filament Run-command
 * affordance on the InstallationResource is the path to apply
 * settings changes to old installs.
 */
class Settings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Settings';

    protected static ?string $title = 'Microweber Defaults';

    protected static ?int $navigationSort = 40;

    protected string $view = 'filament.clusters.microweber.pages.settings';

    /** Bound to the form via Filament's $data convention. */
    public ?array $data = [];

    /**
     * Allowed values for each setting. Source of truth lives here so
     * the Filament Select options and the unit tests stay in sync.
     */
    public const INSTALL_TYPES = ['symlink', 'standalone'];
    public const DB_DRIVERS    = ['sqlite', 'mysql'];
    public const LANGUAGES     = ['en', 'bg', 'de', 'es', 'fr', 'it', 'pl', 'ru'];

    public function mount(): void
    {
        $this->form->fill([
            'default_install_type' => Setting::get(
                'default_install_type',
                (string) config('virtualmin.default_install_type', 'symlink'),
            ),
            'default_db_driver' => Setting::get(
                'default_db_driver',
                (string) config('virtualmin.default_db_driver', 'sqlite'),
            ),
            'default_language' => Setting::get(
                'default_language',
                (string) config('virtualmin.default_language', 'en'),
            ),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Select::make('default_install_type')
                    ->label('Default install type')
                    ->options(array_combine(self::INSTALL_TYPES, self::INSTALL_TYPES))
                    ->required()
                    ->helperText('symlink shares /usr/share/microweber/latest into each install (small disk footprint, fast updates). standalone is a per-domain copy (slower updates, full isolation).'),

                Select::make('default_db_driver')
                    ->label('Default DB driver')
                    ->options(array_combine(self::DB_DRIVERS, self::DB_DRIVERS))
                    ->required()
                    ->helperText('Driver new installs use unless the webhook payload overrides. mysql gives one DB per install (Virtualmin provisions it); sqlite keeps a per-domain file under storage/.'),

                Select::make('default_language')
                    ->label('Default language')
                    ->options(array_combine(self::LANGUAGES, self::LANGUAGES))
                    ->required()
                    ->helperText('Microweber UI locale a fresh install boots with.'),
            ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        foreach ($state as $key => $value) {
            Setting::set($key, (string) $value);
            // Reflect immediately so this same request and any
            // subsequent code in this lifecycle reads the new value.
            config(["virtualmin.{$key}" => (string) $value]);
        }

        Notification::make()
            ->title('Settings saved')
            ->body('New defaults take effect on the next domain provisioning.')
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Save')
                ->color('primary')
                ->icon('heroicon-o-check')
                ->action('save'),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Jobs\ApplyEnvVarsToWebsites;
use App\Models\Setting;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use UnitEnum;

/**
 * Microweber → Global Env Vars — operator editor for a single
 * KEY=VALUE textarea that gets fanned out into every install's
 * `.env` file.
 *
 * Distinct from the per-row "Edit .env" action on the
 * MicroweberInstallationResource (added in fil02): this page sets
 * vars that apply to ALL installs cluster-wide; the per-row
 * action edits one install's full `.env`. The two coexist because
 * the vendor `MicroweberEnvFileWebsiteApply` wraps cluster-wide
 * vars in `### MW_ENV_VARS_APPLY ###` markers, leaving any
 * per-install operator edits outside the markers untouched.
 *
 * Storage: `Setting::set('microweber.env_vars', $textarea)` —
 * preserves the operator's exact textarea (whitespace, comments,
 * order) so re-opening the page shows the same content. The
 * apply job parses the textarea into a key→value array and calls
 * the vendor applier.
 *
 * On Save:
 *   1. Persist textarea to the Setting row
 *   2. Dispatch ApplyEnvVarsToWebsites
 *   3. Notification with apply-count expectation
 */
class EnvVars extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-key';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Global Env Vars';

    protected static ?string $title = 'Global Env Vars';

    protected static ?int $navigationSort = 60;

    protected string $view = 'filament.clusters.microweber.pages.envvars';

    public ?array $data = [];

    public const SETTING_KEY = 'microweber.env_vars';

    public function mount(): void
    {
        $this->form->fill([
            'env_vars' => Setting::get(self::SETTING_KEY, '') ?? '',
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Textarea::make('env_vars')
                    ->label('KEY=VALUE pairs (one per line)')
                    ->rows(15)
                    ->autosize(false)
                    ->extraInputAttributes(['style' => 'font-family: monospace;'])
                    ->placeholder("FOO=bar\nMW_FEATURE_X=true\n# lines starting with # are ignored")
                    ->helperText('Saved cluster-wide. Apply job rewrites the ### MW_ENV_VARS_APPLY ### block in every install\'s .env, leaving per-install operator edits intact.'),
            ]);
    }

    public function save(): void
    {
        $state = $this->form->getState();
        $textarea = (string) ($state['env_vars'] ?? '');

        Setting::set(self::SETTING_KEY, $textarea);

        $parsed = ApplyEnvVarsToWebsites::parseTextarea($textarea);
        if ($parsed === []) {
            Notification::make()
                ->title('Saved (empty)')
                ->body('No KEY=VALUE pairs detected — installs will not be touched.')
                ->warning()
                ->send();
            return;
        }

        ApplyEnvVarsToWebsites::dispatch();

        Notification::make()
            ->title('Env vars saved')
            ->body(count($parsed) . ' var(s) queued for apply across every install. Watch under Microweber → Queue Jobs.')
            ->success()
            ->send();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Save + apply to all installs')
                ->color('primary')
                ->icon('heroicon-o-check')
                ->action('save'),
            Action::make('apply')
                ->label('Re-apply to all installs (without editing)')
                ->color('gray')
                ->icon('heroicon-o-arrow-path')
                ->requiresConfirmation()
                ->modalDescription('Dispatches the apply job without re-writing the saved textarea. Useful after a fresh install needs the cluster vars.')
                ->action(function () {
                    ApplyEnvVarsToWebsites::dispatch();
                    Notification::make()
                        ->title('Apply job queued')
                        ->success()
                        ->send();
                }),
        ];
    }
}

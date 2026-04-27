<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Services\VirtualminCliService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Throwable;
use UnitEnum;

/**
 * Microweber → PHP Manager — operator-facing per-domain PHP
 * version + execution-mode + ini-directive editor.
 *
 * Three independently submittable forms on one page:
 *
 *   1. **PHP version** — pick from `virtualmin list-available-php`,
 *      apply via `set-php-directory --version=X`. The vendor CLI
 *      switches the SAPI Apache uses for that domain.
 *
 *   2. **Execution mode** — `mod_php | cgi | fcgid | fpm`. Applied
 *      via `modify-web --mode=X`. fcgid is the project's standard
 *      (see `ensure_fcgid_mode` in plugin/virtual_feature.pl); the
 *      manager exists so an operator can troubleshoot a domain
 *      that's drifted to fpm without dropping to a shell.
 *
 *   3. **php.ini** — name=value textarea, parsed line-by-line
 *      and applied via `modify-php-ini --ini-name X --ini-value Y`
 *      (one flag pair per directive). Reads the current values
 *      via `list-php-ini --multiline` so the form pre-fills with
 *      what the domain is actually running.
 *
 * Domain selector at the top drives all three forms — switching
 * the dropdown re-reads version/mode/ini for the new domain.
 */
class PhpManager extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-bolt';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'PHP Manager';

    protected static ?string $title = 'Per-domain PHP manager';

    protected static ?int $navigationSort = 70;

    protected string $view = 'filament.clusters.microweber.pages.php-manager';

    /** Domain currently selected. Drives every read/write. */
    public ?string $selectedDomain = null;

    /** All domains the CLI knows about — populated on mount. */
    public array $domains = [];

    /** PHP versions virtualmin can switch this host to. */
    public array $availableVersions = [];

    /** Live snapshot of the selected domain's PHP state. */
    public ?string $currentVersion = null;
    public ?string $currentMode    = null;
    public string  $currentIni     = '';

    /** Form data for the three forms. Same `$data` array, three keys. */
    public ?array $data = [];

    public const EXECUTION_MODES = ['mod_php', 'cgi', 'fcgid', 'fpm'];

    /**
     * Curated list of directives the manager reads + pre-fills.
     * `virtualmin list-php-ini` doesn't have a "list everything"
     * mode — the caller has to name each directive. This list
     * covers the directives operators most often tune; anything
     * else can be appended in the textarea before save.
     */
    public const COMMON_INI_DIRECTIVES = [
        'memory_limit',
        'post_max_size',
        'upload_max_filesize',
        'max_execution_time',
        'max_input_time',
        'max_input_vars',
        'error_log',
        'display_errors',
        'error_reporting',
        'date.timezone',
    ];

    public function mount(VirtualminCliService $virtualmin): void
    {
        $this->domains = $virtualmin->listDomains();
        $this->availableVersions = $virtualmin->listAvailablePhpVersions();

        if ($this->selectedDomain === null && $this->domains !== []) {
            $this->selectedDomain = $this->domains[0];
        }

        $this->refreshDomainState($virtualmin);

        $this->form->fill([
            'selectedDomain' => $this->selectedDomain,
            'php_version'    => $this->currentVersion,
            'php_mode'       => $this->currentMode,
            'php_ini'        => $this->currentIni,
        ]);
    }

    /**
     * Re-read PHP state for the selected domain — version, mode,
     * ini textarea snapshot. Called from `mount()` and after every
     * apply action so the form reflects what's now on disk.
     */
    protected function refreshDomainState(?VirtualminCliService $virtualmin = null): void
    {
        $virtualmin ??= app(VirtualminCliService::class);

        if ($this->selectedDomain === null) {
            $this->currentVersion = null;
            $this->currentMode    = null;
            $this->currentIni     = '';
            return;
        }

        try {
            $this->currentVersion = $virtualmin->getPhpVersion($this->selectedDomain);
        } catch (Throwable) {
            $this->currentVersion = null;
        }

        $this->currentMode = $this->readModeFromListDomains($virtualmin, $this->selectedDomain);

        try {
            $iniMap = $virtualmin->listPhpIni($this->selectedDomain, self::COMMON_INI_DIRECTIVES);
        } catch (Throwable) {
            $iniMap = [];
        }
        $this->currentIni = self::renderIni($iniMap);
    }

    /**
     * Read php_execution_mode from the structured `list-domains
     * --json` output. Avoids parsing modify-web's free-form text.
     */
    protected function readModeFromListDomains(VirtualminCliService $virtualmin, string $domain): ?string
    {
        try {
            $info = $virtualmin->getDomain($domain);
        } catch (Throwable) {
            return null;
        }
        if (!is_array($info)) {
            return null;
        }
        $values = $info['values'] ?? $info;
        $mode   = $values['php_execution_mode'] ?? null;
        if (is_array($mode)) {
            $mode = $mode[0] ?? null;
        }
        return is_string($mode) ? $mode : null;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Select::make('selectedDomain')
                    ->label('Domain')
                    ->options(fn () => array_combine($this->domains, $this->domains))
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state): void {
                        $this->selectedDomain = (string) $state;
                        $this->refreshDomainState();
                        $this->form->fill([
                            'selectedDomain' => $this->selectedDomain,
                            'php_version'    => $this->currentVersion,
                            'php_mode'       => $this->currentMode,
                            'php_ini'        => $this->currentIni,
                        ]);
                    }),

                Select::make('php_version')
                    ->label('PHP version')
                    ->options(fn () => array_combine($this->availableVersions, $this->availableVersions)),

                Select::make('php_mode')
                    ->label('Execution mode')
                    ->options(array_combine(self::EXECUTION_MODES, self::EXECUTION_MODES)),

                Textarea::make('php_ini')
                    ->label('php.ini directives (one per line: name = value)')
                    ->rows(15)
                    ->autosize(false)
                    ->extraInputAttributes(['style' => 'font-family: monospace;'])
                    ->helperText('Lines starting with # are ignored. Empty values are skipped (operators wanting to reset a directive should use modify-php-ini --remove from the CLI).'),
            ]);
    }

    // ----------------------------------------------------------------
    // Header actions — three independent submit buttons
    // ----------------------------------------------------------------

    protected function getHeaderActions(): array
    {
        return [
            Action::make('refresh')
                ->label('Refresh')
                ->color('gray')
                ->icon('heroicon-o-arrow-path')
                ->action(fn () => $this->refreshDomainState()),

            Action::make('apply_version')
                ->label('Apply PHP version')
                ->color('primary')
                ->icon('heroicon-o-cube-transparent')
                ->visible(fn () => $this->selectedDomain !== null)
                ->requiresConfirmation()
                ->modalDescription(fn () => "Switch {$this->selectedDomain} to PHP " . ($this->data['php_version'] ?? '?') . " via virtualmin set-php-directory.")
                ->action(function (VirtualminCliService $virtualmin): void {
                    $version = (string) ($this->data['php_version'] ?? '');
                    $this->callCli('set PHP version', fn () => $virtualmin->setPhpVersion($this->selectedDomain, $version));
                }),

            Action::make('apply_mode')
                ->label('Apply execution mode')
                ->color('warning')
                ->icon('heroicon-o-cog-6-tooth')
                ->visible(fn () => $this->selectedDomain !== null)
                ->requiresConfirmation()
                ->modalDescription(fn () => "Switch {$this->selectedDomain} to " . ($this->data['php_mode'] ?? '?') . " mode via virtualmin modify-web --mode.")
                ->action(function (VirtualminCliService $virtualmin): void {
                    $mode = (string) ($this->data['php_mode'] ?? '');
                    $this->callCli('set PHP mode', fn () => $virtualmin->setPhpMode($this->selectedDomain, $mode));
                }),

            Action::make('apply_ini')
                ->label('Apply php.ini changes')
                ->color('success')
                ->icon('heroicon-o-document-text')
                ->visible(fn () => $this->selectedDomain !== null)
                ->action(function (VirtualminCliService $virtualmin): void {
                    $textarea = (string) ($this->data['php_ini'] ?? '');
                    $values   = self::parseIni($textarea);
                    if ($values === []) {
                        Notification::make()
                            ->title('Nothing to apply')
                            ->body('No name=value pairs detected.')
                            ->warning()
                            ->send();
                        return;
                    }
                    $this->callCli(
                        'modify php.ini (' . count($values) . ' directive' . (count($values) === 1 ? '' : 's') . ')',
                        fn () => $virtualmin->setPhpIni($this->selectedDomain, $values),
                    );
                }),
        ];
    }

    /**
     * Run a Virtualmin CLI call and surface the outcome as a
     * Notification + refresh the on-screen snapshot so changes
     * are visible.
     */
    protected function callCli(string $label, callable $run): void
    {
        try {
            $result = $run();
        } catch (Throwable $e) {
            Notification::make()
                ->title("Failed to {$label}")
                ->body($e->getMessage())
                ->danger()
                ->send();
            return;
        }

        $status = (string) ($result['status'] ?? 'error');
        if ($status !== 'success') {
            $msg = trim((string) ($result['error'] ?? '')) ?: trim((string) ($result['output'] ?? '')) ?: 'unknown';
            Notification::make()
                ->title("Failed to {$label}")
                ->body($msg)
                ->danger()
                ->send();
            return;
        }

        Notification::make()
            ->title("Applied: {$label}")
            ->success()
            ->send();

        $this->refreshDomainState();
    }

    // ----------------------------------------------------------------
    // INI parse / render helpers — pure, testable.
    // ----------------------------------------------------------------

    /**
     * Render a name→value map as the textarea sees it. One
     * directive per line, sorted by name for stable diffs.
     *
     * @param array<string, string> $map
     */
    public static function renderIni(array $map): string
    {
        ksort($map);
        $lines = [];
        foreach ($map as $k => $v) {
            $lines[] = "{$k} = {$v}";
        }
        return implode("\n", $lines);
    }

    /**
     * Parse the operator's textarea into a name→value map. Lines
     * are `name = value` with whitespace tolerance. Lines without
     * `=` and empty values are skipped (no-op rather than reset
     * — virtualmin's modify-php-ini interprets empty values as
     * "set to empty string", which usually isn't what the
     * operator meant).
     *
     * @return array<string, string>
     */
    public static function parseIni(string $textarea): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $textarea) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || $line[0] === ';') {
                continue;
            }
            $eq = strpos($line, '=');
            if ($eq === false) {
                continue;
            }
            $key = trim(substr($line, 0, $eq));
            $val = trim(substr($line, $eq + 1));
            if ($key === '' || $val === '') {
                continue;
            }
            $out[$key] = $val;
        }
        return $out;
    }
}

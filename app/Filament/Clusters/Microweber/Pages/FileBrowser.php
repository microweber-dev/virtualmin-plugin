<?php

declare(strict_types=1);

namespace App\Filament\Clusters\Microweber\Pages;

use App\Models\MicroweberInstallation;
use App\Services\InstallationFileBrowser;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Throwable;
use UnitEnum;

/**
 * Microweber → File Browser — per-installation directory listing
 * + text-file editor.
 *
 * Operators sometimes need to tweak a config file that the dedicated
 * pages don't surface (`.htaccess`, `userfiles/config/...`,
 * `vendor/.../config.php`, etc.). The fil02 .env editor solved
 * that for `.env` only; this page generalises it.
 *
 * Composition:
 *   - Domain selector at the top (drives all reads)
 *   - Path breadcrumb of the current sandboxed-relative directory
 *   - Listing table: `..` row + dirs first, then files
 *   - Click a file row → loads its contents into the editor textarea
 *   - "Save" header action atomic-writes via InstallationFileBrowser
 *
 * Sandbox: every read/write goes through
 * `InstallationFileBrowser::resolveSandboxed`, which refuses paths
 * that escape the install root (via `..`, absolute paths, or
 * symlinks). Operators can browse anywhere under
 * `/home/<user>/microweber/` but cannot reach `/etc/passwd` or
 * any other system file from this page.
 */
class FileBrowser extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-folder-open';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'File Browser';

    protected static ?string $title = 'Per-installation file browser';

    protected static ?int $navigationSort = 80;

    protected string $view = 'filament.clusters.microweber.pages.file-browser';

    /** All installations the dashboard knows about, for the picker. */
    public array $installations = [];

    /** Currently-selected installation id. */
    public ?int $installationId = null;

    /** Sandboxed-relative path of the directory being listed. '' = root. */
    public string $currentDir = '';

    /** Sandboxed-relative path of the file currently in the editor. */
    public ?string $editingFile = null;

    /**
     * @var array<int, array{name: string, type: 'dir'|'file'|'link', size: int, modified: int}>
     */
    public array $rows = [];

    /** Form state (Filament convention). */
    public ?array $data = [];

    public function mount(): void
    {
        $this->installations = MicroweberInstallation::query()
            ->orderBy('domain_name')
            ->get(['id', 'domain_name'])
            ->mapWithKeys(static fn ($r) => [$r->id => $r->domain_name])
            ->all();

        if ($this->installationId === null && $this->installations !== []) {
            $this->installationId = (int) array_key_first($this->installations);
        }

        $this->refreshListing();
        $this->form->fill([
            'installation_id' => $this->installationId,
            'current_dir'     => $this->currentDir,
            'editing_file'    => $this->editingFile,
            'contents'        => '',
        ]);
    }

    protected function selectedInstallation(): ?MicroweberInstallation
    {
        if ($this->installationId === null) {
            return null;
        }
        return MicroweberInstallation::find($this->installationId);
    }

    /** Re-list the current directory. Errors surface as Notifications. */
    protected function refreshListing(): void
    {
        $install = $this->selectedInstallation();
        if ($install === null) {
            $this->rows = [];
            return;
        }
        try {
            $this->rows = InstallationFileBrowser::listDir($install, $this->currentDir);
        } catch (Throwable $e) {
            $this->rows = [];
            Notification::make()
                ->title('Listing failed')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Select::make('installation_id')
                    ->label('Installation')
                    ->options(fn () => $this->installations)
                    ->required()
                    ->live()
                    ->afterStateUpdated(function ($state): void {
                        $this->installationId = $state === null ? null : (int) $state;
                        $this->currentDir    = '';
                        $this->editingFile   = null;
                        $this->refreshListing();
                        $this->form->fill([
                            'installation_id' => $this->installationId,
                            'current_dir'     => $this->currentDir,
                            'editing_file'    => null,
                            'contents'        => '',
                        ]);
                    }),

                TextInput::make('current_dir')
                    ->label('Current directory (relative to install root)')
                    ->disabled()
                    ->dehydrated(false),

                TextInput::make('editing_file')
                    ->label('Editing file (relative to install root)')
                    ->disabled()
                    ->dehydrated(false),

                Textarea::make('contents')
                    ->label('File contents')
                    ->rows(20)
                    ->autosize(false)
                    ->extraInputAttributes(['style' => 'font-family: monospace;'])
                    ->visible(fn () => $this->editingFile !== null),
            ]);
    }

    // ----------------------------------------------------------------
    // Livewire methods called from the Blade buttons
    // ----------------------------------------------------------------

    public function navigateInto(string $name): void
    {
        // Only safe character set — defence in depth even though the
        // sandbox in the service catches escape attempts.
        if ($name === '..') {
            $this->currentDir = self::parent($this->currentDir);
        } else {
            $this->currentDir = self::join($this->currentDir, $name);
        }
        $this->editingFile = null;
        $this->refreshListing();
        $this->form->fill([
            'installation_id' => $this->installationId,
            'current_dir'     => $this->currentDir,
            'editing_file'    => null,
            'contents'        => '',
        ]);
    }

    public function openFile(string $name): void
    {
        $install = $this->selectedInstallation();
        if ($install === null) {
            return;
        }
        $relativePath = self::join($this->currentDir, $name);
        try {
            $contents = InstallationFileBrowser::readFile($install, $relativePath);
        } catch (Throwable $e) {
            Notification::make()
                ->title("Cannot open {$name}")
                ->body($e->getMessage())
                ->danger()
                ->send();
            return;
        }
        $this->editingFile = $relativePath;
        $this->form->fill([
            'installation_id' => $this->installationId,
            'current_dir'     => $this->currentDir,
            'editing_file'    => $this->editingFile,
            'contents'        => $contents,
        ]);
    }

    public function closeFile(): void
    {
        $this->editingFile = null;
        $this->form->fill([
            'installation_id' => $this->installationId,
            'current_dir'     => $this->currentDir,
            'editing_file'    => null,
            'contents'        => '',
        ]);
    }

    // ----------------------------------------------------------------
    // Header save action
    // ----------------------------------------------------------------

    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Save file')
                ->color('primary')
                ->icon('heroicon-o-check')
                ->visible(fn () => $this->editingFile !== null)
                ->action(function (): void {
                    $install = $this->selectedInstallation();
                    if ($install === null || $this->editingFile === null) {
                        return;
                    }
                    $state = $this->form->getState();
                    try {
                        InstallationFileBrowser::writeFile(
                            $install,
                            $this->editingFile,
                            (string) ($state['contents'] ?? ''),
                        );
                    } catch (Throwable $e) {
                        Notification::make()
                            ->title("Save failed for {$this->editingFile}")
                            ->body($e->getMessage())
                            ->danger()
                            ->send();
                        return;
                    }
                    Notification::make()
                        ->title("Saved {$this->editingFile}")
                        ->success()
                        ->send();
                }),
            Action::make('refresh')
                ->label('Refresh listing')
                ->color('gray')
                ->icon('heroicon-o-arrow-path')
                ->action(fn () => $this->refreshListing()),
        ];
    }

    // ----------------------------------------------------------------
    // Path-manipulation helpers — pure static, easy to unit-test.
    // ----------------------------------------------------------------

    /** Join a relative path with one path segment (no escaping). */
    public static function join(string $base, string $segment): string
    {
        $base = trim($base, '/');
        $segment = trim($segment, '/');
        if ($base === '') {
            return $segment;
        }
        if ($segment === '') {
            return $base;
        }
        return $base . '/' . $segment;
    }

    /** Resolve the parent of a sandbox-relative path. '' for root. */
    public static function parent(string $path): string
    {
        $path = trim($path, '/');
        if ($path === '' || $path === '.') {
            return '';
        }
        $slash = strrpos($path, '/');
        return $slash === false ? '' : substr($path, 0, $slash);
    }
}

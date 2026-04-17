# 06 — Filament Admin UI: Migration Plan

> **Purpose**: Map every Filament page/resource in the old PhyrePanel Microweber module to the new Virtualmin-integrated Laravel dashboard.

---

## Current Filament Structure (PhyrePanel)

```
Filament/Clusters/
├── MicroweberCluster.php                    → Navigation cluster (Server Management)
└── Microweber/
    ├── Pages/
    │   ├── Version.php                      → MW version & update management
    │   ├── Settings.php                     → Installation defaults
    │   ├── Whitelabel.php                   → Branding/whitelabel settings
    │   ├── EnvVars.php                      → Environment variables
    │   └── Utilities.php                    → Bulk operations
    └── Resources/
        ├── InstallationResource.php         → CRUD for MicroweberInstallation
        └── InstallationResource/Pages/
            └── ListInstallations.php        → List view
```

---

## Page-by-Page Migration

### 1. `MicroweberCluster`

**Old**:
```php
class MicroweberCluster extends Cluster
{
    protected static ?string $navigationIcon = 'mw-mw_logo_small_white';
    protected static ?string $navigationGroup = 'Server Management';
}
```

**New**: ✅ **KEEP AS-IS** — No PhyrePanel dependency. Just change navigation group name if desired.

```php
class MicroweberCluster extends Cluster
{
    protected static ?string $navigationIcon = 'mw-mw_logo_small_white';
    protected static ?string $navigationGroup = 'Microweber Management';
}
```

---

### 2. `Version` Page ★

**Status**: ✅ **KEEP** — Fully Microweber-specific

**What it does**:
- Shows current installed MW version
- Shows latest available MW version
- Lists supported templates, modules, languages
- "Check for Updates" button dispatches `DownloadMicroweber` job

**Changes needed**:
- None! This page only talks to `MicroweberComposerClientHelper` and `MicroweberAppPathHelper`
- Remove `use App\ShellApi` import (not actually used in this file)

---

### 3. `Settings` Page

**Status**: ✅ **KEEP** — All settings are Microweber-specific

**Current settings**:
| Setting | Description | Change? |
|---------|-------------|---------|
| `default_installation_template` | Default MW template (Default, Big2) | No |
| `default_installation_language` | Default language (en, bg) | No |
| `default_installation_type` | Symlink vs Standalone | No |
| `show_installing_app_notifications` | Show install notifications | No |
| `instantly_install_ssl_certificate` | Auto-SSL on install | **Yes** — Virtualmin handles SSL |
| `allow_customers_to_choose_installation_type` | Customer choice | No |
| `allow_customers_to_choose_installation_database_driver` | Customer DB choice | No |
| `database_driver` | MySQL vs SQLite | No |
| `update_app_channel` | stable/beta/development | No |
| `update_app_automatically` | Auto-update toggle | No |
| `update_templates_automatically` | Auto-update templates | No |
| `website_manager` | WHMCS / MW SaaS | No |
| `website_manager_url` | Manager URL | No |
| `get_package_manager_urls_from_website_manager` | Package URLs | No |
| `allow_resellers_to_use_their_own_white_label` | Reseller whitelabel | No |

**Changes**:
- Remove `instantly_install_ssl_certificate` (Virtualmin handles SSL)
- The `save()` method calls `Artisan::call('microweber:reinstall-installations')` — keep this

---

### 4. `Whitelabel` Page

**Status**: ✅ **KEEP** — Fully Microweber-specific

**What it does**:
- License key verification via MW Composer Client
- Brand name, favicon, logos
- Support URLs, marketplace config
- Admin colors (SASS)

**Changes needed**: None — no PhyrePanel dependency

---

### 5. `EnvVars` Page

**Status**: ✅ **KEEP** — Fully Microweber-specific

**What it does**:
- Custom environment variables editor (KEY=VALUE textarea)
- On save, dispatches `UpdateEnvVarsToWebsites` job synchronously

**Changes needed**: None — no PhyrePanel dependency

---

### 6. `Utilities` Page ★

**Status**: 🔄 **ADAPT** — Uses jobs that need Shell adapter changes

**Current actions**:
| Action | Job | Change? |
|--------|-----|---------|
| Clear Cache (All) | `RunInstallationCommands('cache:clear')` | Adapt shell executor |
| Composer Publish Assets | `RunInstallationCommands('composer:publish-assets')` | Adapt shell executor |
| Composer Dump (All) | `RunInstallationCommands('composer:dump')` | Adapt shell executor |
| Vendor Assets Symlink | `RunInstallationCommands('microweber:vendor-assets-symlink')` | Adapt shell executor |
| Reload Modules | `RunInstallationCommands('microweber:reload-database')` | Adapt shell executor |
| Run Custom Command | `RunInstallationCommands($data['command'])` | Adapt shell executor |
| Per-installation cache clear | `RunInstallationCommands('cache:clear', $id)` | Adapt shell executor |
| Per-installation composer dump | `RunInstallationCommands('composer:dump', $id)` | Adapt shell executor |

**Changes**:
- `RunInstallationCommands` job currently gets `system_username` from `HostingSubscription` model → change to read from `MicroweberInstallation::system_username` (new field) or query Virtualmin API
- Replace `ShellApi::exec()` with `Process::run()` (Symfony Process via Laravel facade)

---

### 7. `InstallationResource`

**Status**: 🔄 **ADAPT** — Domain relation changes

**Current table columns**:
```php
Tables\Columns\TextColumn::make('domain.domain')->label('Domain'),
Tables\Columns\TextColumn::make('app_version')->label('Version'),
Tables\Columns\TextColumn::make('installation_type')->label('Type'),
Tables\Columns\TextColumn::make('template')->label('Template'),
```

**Changes**:
- `domain.domain` → `domain_name` (direct string field instead of relation)
- Add `system_username` column
- Add actions: Open Admin, Open Frontend, Clear Cache, View Logs

**New resource definition**:
```php
public static function table(Table $table): Table
{
    return $table
        ->columns([
            Tables\Columns\TextColumn::make('domain_name')
                ->label('Domain')
                ->searchable()
                ->url(fn ($record) => "https://{$record->domain_name}", shouldOpenInNewTab: true),
            Tables\Columns\TextColumn::make('app_version')
                ->label('Version')
                ->badge(),
            Tables\Columns\TextColumn::make('installation_type')
                ->label('Type')
                ->badge()
                ->color(fn (string $state): string => match ($state) {
                    'symlink' => 'info',
                    'standalone' => 'warning',
                    default => 'gray',
                }),
            Tables\Columns\TextColumn::make('template')
                ->label('Template'),
            Tables\Columns\TextColumn::make('system_username')
                ->label('System User')
                ->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('installation_path')
                ->label('Path')
                ->toggleable(isToggledHiddenByDefault: true),
            Tables\Columns\TextColumn::make('created_at')
                ->label('Installed')
                ->dateTime()
                ->sortable(),
        ])
        ->actions([
            Tables\Actions\Action::make('openAdmin')
                ->label('Admin')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url(fn ($record) => "https://{$record->domain_name}/admin")
                ->openUrlInNewTab(),
            Tables\Actions\Action::make('clearCache')
                ->label('Clear Cache')
                ->icon('heroicon-o-trash')
                ->requiresConfirmation()
                ->action(fn ($record) => RunInstallationCommands::dispatch('cache:clear', $record->id)),
        ]);
}
```

---

## NEW Pages to Add

### 8. `Domains` Page (NEW)

A new page that shows Virtualmin domains and their Microweber status:

```php
class Domains extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-globe-alt';
    protected static ?string $cluster = MicroweberCluster::class;
    protected static ?int $navigationSort = 0;

    // Lists all Virtualmin domains with:
    // - Domain name
    // - MW installed? (yes/no badge)
    // - MW version (if installed)
    // - PHP version
    // - Status (active/suspended)
    // - Actions: Install MW, Open Admin, etc.
}
```

This page queries the Virtualmin API via `VirtualminApiService::listDomains()` and cross-references with `MicroweberInstallation` records.

### 9. `ServerStatus` Widget (NEW)

A dashboard widget showing:
- Total domains on server
- Total MW installations
- Disk usage
- PHP versions available
- MW version status

---

## Filament Navigation Structure (New)

```
📦 Microweber Management
├── 🌐 Domains                   ← NEW: All Virtualmin domains + MW status
├── 📋 Installations             ← Adapted: MicroweberInstallation list
├── 🔖 Version                   ← Kept: MW version/update management
├── ⚙️ Settings                  ← Kept: Installation defaults
├── 🏷️ Whitelabel                ← Kept: Branding settings
├── 📝 Env Variables             ← Kept: Environment variables
└── 🔧 Utilities                 ← Adapted: Bulk operations
```

---

## Views to Migrate

The Utilities and Version pages use custom Blade views:

```
resources/views/microweber/filament/admin/pages/
├── utilities.blade.php    → Keep, minor updates
└── version.blade.php      → Keep as-is
```

These views render data provided by `getViewData()` and don't contain PhyrePanel-specific markup.

---

## Summary of Changes

| Component | Action | Effort |
|-----------|--------|--------|
| `MicroweberCluster` | Keep, rename group | 🟢 Trivial |
| `Version` page | Keep as-is | 🟢 None |
| `Settings` page | Remove SSL setting | 🟢 Trivial |
| `Whitelabel` page | Keep as-is | 🟢 None |
| `EnvVars` page | Keep as-is | 🟢 None |
| `Utilities` page | Adapt shell execution | 🟡 Small |
| `InstallationResource` | Change domain relation | 🟡 Small |
| `Domains` page | **NEW** | 🟠 Medium |
| `ServerStatus` widget | **NEW** | 🟡 Small |

<?php

declare(strict_types=1);

namespace App\Filament\Resources\MicroweberInstallations;

use App\Filament\Resources\MicroweberInstallations\Pages\ListMicroweberInstallations;
use App\Models\MicroweberInstallation;
use BackedEnum;
use Filament\Resources\Resource;
use UnitEnum;

/**
 * Filament resource over `microweber_installations`.
 *
 * Operators reach this through Microweber Management → Installations
 * to see what the dashboard knows about each per-domain MW install.
 * Create/Edit forms for the Eloquent row itself are intentionally
 * omitted: install rows are authored by the webhook handlers, not
 * by humans, and editing them by hand drifts state away from disk.
 *
 * Per-row Actions on the list page DO mutate state, but always
 * through the same job/CLI pipeline as the API:
 *
 *   - Delete         → DeleteVirtualminDomainJob (FPM-restart-safe)
 *   - Edit .env      → atomic file write to /home/<user>/microweber/.env
 *
 * The Utilities page is the place for cluster-wide maintenance.
 */
class MicroweberInstallationResource extends Resource
{
    protected static ?string $model = MicroweberInstallation::class;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-server-stack';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Installations';

    protected static ?string $modelLabel = 'Microweber installation';

    protected static ?int $navigationSort = 20;

    public static function getPages(): array
    {
        return [
            'index' => ListMicroweberInstallations::route('/'),
        ];
    }
}

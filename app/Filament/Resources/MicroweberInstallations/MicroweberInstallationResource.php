<?php

declare(strict_types=1);

namespace App\Filament\Resources\MicroweberInstallations;

use App\Filament\Resources\MicroweberInstallations\Pages\ListMicroweberInstallations;
use App\Models\MicroweberInstallation;
use BackedEnum;
use Filament\Resources\Resource;
use UnitEnum;

/**
 * Read-only Filament resource over `microweber_installations`.
 *
 * Operators reach this through Microweber Management → Installations
 * to see what the dashboard knows about each per-domain MW install.
 * Create/Edit forms are intentionally omitted: install rows are
 * authored by the webhook handlers, not by humans, and editing them
 * by hand drifts state away from disk. The Utilities page is the
 * place to act on these rows.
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

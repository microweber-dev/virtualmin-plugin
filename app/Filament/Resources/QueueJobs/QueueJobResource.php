<?php

declare(strict_types=1);

namespace App\Filament\Resources\QueueJobs;

use App\Filament\Resources\QueueJobs\Pages\ListQueueJobs;
use App\Models\QueueJob;
use BackedEnum;
use Filament\Resources\Resource;
use UnitEnum;

/**
 * Read-only operator view over the database queue (`jobs` table).
 *
 * Surfaces what's pending / in-flight so an operator can confirm the
 * queue is draining without SSHing to run `supervisorctl status` or
 * `php artisan queue:monitor`. The navigation badge shows the live
 * pending count (red when > 50 — likely a stuck worker).
 */
class QueueJobResource extends Resource
{
    protected static ?string $model = QueueJob::class;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-queue-list';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Queue';

    protected static ?string $modelLabel = 'queued job';

    protected static ?int $navigationSort = 80;

    public static function getNavigationBadge(): ?string
    {
        $count = QueueJob::count();
        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return QueueJob::count() > 50 ? 'danger' : 'gray';
    }

    public static function getPages(): array
    {
        return [
            'index' => ListQueueJobs::route('/'),
        ];
    }
}

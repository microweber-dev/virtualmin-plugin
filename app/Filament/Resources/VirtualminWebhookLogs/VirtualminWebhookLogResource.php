<?php

declare(strict_types=1);

namespace App\Filament\Resources\VirtualminWebhookLogs;

use App\Filament\Resources\VirtualminWebhookLogs\Pages\ListVirtualminWebhookLogs;
use App\Models\VirtualminWebhookLog;
use BackedEnum;
use Filament\Resources\Resource;
use UnitEnum;

/**
 * Read-only audit view over `virtualmin_webhook_logs`.
 *
 * Operators reach this through Microweber Management → Webhook Log
 * to see every inbound request from the Virtualmin Perl plugin —
 * accepted, rejected, processed, or failed. The Filament list page
 * provides the four-state filter and the source-ip column for
 * triaging "did this domain create even reach us?" tickets.
 */
class VirtualminWebhookLogResource extends Resource
{
    protected static ?string $model = VirtualminWebhookLog::class;

    protected static string | BackedEnum | null $navigationIcon = 'heroicon-o-bell-alert';

    protected static string | UnitEnum | null $navigationGroup = 'Microweber Management';

    protected static ?string $navigationLabel = 'Webhook Log';

    protected static ?string $modelLabel = 'webhook event';

    protected static ?int $navigationSort = 70;

    public static function getPages(): array
    {
        return [
            'index' => ListVirtualminWebhookLogs::route('/'),
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Filament\Resources\VirtualminWebhookLogs\Pages;

use App\Filament\Resources\VirtualminWebhookLogs\VirtualminWebhookLogResource;
use App\Models\VirtualminWebhookLog;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ListVirtualminWebhookLogs extends ListRecords
{
    protected static string $resource = VirtualminWebhookLogResource::class;

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')
                    ->label('When')
                    ->dateTime('Y-m-d H:i:s')
                    ->sortable()
                    ->since()
                    ->tooltip(fn ($record) => $record->created_at?->toIso8601String()),
                TextColumn::make('event')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('domain')
                    ->searchable()
                    ->sortable()
                    ->wrap(),
                BadgeColumn::make('status')
                    ->colors([
                        'success' => VirtualminWebhookLog::STATUS_PROCESSED,
                        'info' => VirtualminWebhookLog::STATUS_RECEIVED,
                        'warning' => VirtualminWebhookLog::STATUS_REJECTED,
                        'danger' => VirtualminWebhookLog::STATUS_FAILED,
                    ]),
                TextColumn::make('source_ip')
                    ->label('From')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('error')
                    ->label('Reason / error')
                    ->wrap()
                    ->limit(80),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    VirtualminWebhookLog::STATUS_RECEIVED => 'Received',
                    VirtualminWebhookLog::STATUS_PROCESSED => 'Processed',
                    VirtualminWebhookLog::STATUS_REJECTED => 'Rejected',
                    VirtualminWebhookLog::STATUS_FAILED => 'Failed',
                ]),
                SelectFilter::make('event')->options([
                    'installed' => 'installed',
                    'deleted' => 'deleted',
                    'modified' => 'modified',
                    'enabled' => 'enabled',
                    'disabled' => 'disabled',
                ]),
            ])
            ->defaultSort('created_at', 'desc')
            ->emptyStateHeading('No webhook events')
            ->emptyStateDescription('Events appear here after Virtualmin calls the panel.')
            ->recordUrl(null);
    }
}

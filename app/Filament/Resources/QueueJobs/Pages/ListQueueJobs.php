<?php

declare(strict_types=1);

namespace App\Filament\Resources\QueueJobs\Pages;

use App\Filament\Resources\QueueJobs\QueueJobResource;
use App\Models\QueueJob;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ListQueueJobs extends ListRecords
{
    protected static string $resource = QueueJobResource::class;

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->sortable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('queue')
                    ->badge()
                    ->sortable()
                    ->searchable(),
                TextColumn::make('display_name')
                    ->label('Job')
                    ->searchable(query: function ($query, string $search) {
                        $query->where('payload', 'like', "%{$search}%");
                    })
                    ->wrap(),
                BadgeColumn::make('status')
                    ->colors([
                        'warning' => 'in_flight',
                        'gray' => 'delayed',
                        'success' => 'pending',
                    ]),
                TextColumn::make('attempts')
                    ->numeric()
                    ->sortable()
                    ->color(fn ($state) => $state >= 2 ? 'warning' : null),
                TextColumn::make('created_at')
                    ->label('Queued')
                    ->dateTime('Y-m-d H:i:s')
                    ->since()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('queue')
                    ->options(fn () => QueueJob::query()
                        ->select('queue')
                        ->distinct()
                        ->pluck('queue', 'queue')
                        ->all()),
            ])
            ->defaultSort('id', 'asc')
            ->emptyStateHeading('No jobs queued')
            ->emptyStateDescription('When the queue is empty the workers are caught up. If domain creates aren\'t firing webhooks, check `supervisorctl status microweber:*`.')
            ->poll('10s')
            ->recordUrl(null);
    }
}

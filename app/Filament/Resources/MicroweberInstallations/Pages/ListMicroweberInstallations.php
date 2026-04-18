<?php

declare(strict_types=1);

namespace App\Filament\Resources\MicroweberInstallations\Pages;

use App\Filament\Resources\MicroweberInstallations\MicroweberInstallationResource;
use App\Models\MicroweberInstallation;
use Filament\Resources\Pages\ListRecords;
use Filament\Tables;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ListMicroweberInstallations extends ListRecords
{
    protected static string $resource = MicroweberInstallationResource::class;

    public function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('domain_name')
                    ->label('Domain')
                    ->searchable()
                    ->sortable(),
                TextColumn::make('system_username')
                    ->label('Unix user')
                    ->searchable(),
                BadgeColumn::make('status')
                    ->colors([
                        'success' => MicroweberInstallation::STATUS_ACTIVE,
                        'warning' => MicroweberInstallation::STATUS_DISABLED,
                        'danger'  => MicroweberInstallation::STATUS_ERROR,
                    ]),
                TextColumn::make('installation_type')
                    ->label('Type')
                    ->sortable(),
                TextColumn::make('language')
                    ->label('Lang'),
                TextColumn::make('created_at')
                    ->dateTime('Y-m-d H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: false),
            ])
            ->filters([
                SelectFilter::make('status')->options([
                    MicroweberInstallation::STATUS_ACTIVE   => 'Active',
                    MicroweberInstallation::STATUS_DISABLED => 'Disabled',
                    MicroweberInstallation::STATUS_ERROR    => 'Error',
                ]),
                SelectFilter::make('installation_type')->options([
                    MicroweberInstallation::TYPE_SYMLINK    => 'Symlink',
                    MicroweberInstallation::TYPE_STANDALONE => 'Standalone',
                ]),
            ])
            ->defaultSort('created_at', 'desc');
    }
}

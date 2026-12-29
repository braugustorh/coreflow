<?php

namespace App\Filament\DrillFlow\Resources\Machines\Tables;

use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class MachinesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('identifier')
                    ->label('Identificador')
                    ->badge()
                    ->color('primary')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('model')
                    ->label('Modelo')
                    ->placeholder('—')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('contractor.name')
                    ->label('Contratista')
                    ->badge()
                    ->color('warning')
                    ->visible(fn (): bool => ! (auth()->user()?->isContractor() ?? false))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('drilling_type')
                    ->label('Tipo')
                    ->badge()
                    ->color('info'),

                IconColumn::make('is_active')
                    ->label('Activa')
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('contractor_id')
                    ->label('Contratista')
                    ->relationship('contractor', 'name')
                    ->visible(fn (): bool => ! (auth()->user()?->isContractor() ?? false)),
                TernaryFilter::make('is_active')
                    ->label('Estado'),
            ])
            ->actions([
                EditAction::make(),
            ]);
    }
}

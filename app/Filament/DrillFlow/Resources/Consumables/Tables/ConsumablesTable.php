<?php

namespace App\Filament\DrillFlow\Resources\Consumables\Tables;

use App\Models\DrillFlow\Consumable;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ConsumablesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')
                    ->label('Código')
                    ->badge()
                    ->color('primary')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('name')
                    ->label('Producto')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('brand')
                    ->label('Marca')
                    ->placeholder('—')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('category')
                    ->label('Categoría')
                    ->formatStateUsing(fn (?string $state): string => Consumable::CATEGORY_LABELS[$state] ?? ($state ?? '—'))
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        Consumable::CATEGORY_ADDITIVE => 'info',
                        Consumable::CATEGORY_STEEL => 'warning',
                        Consumable::CATEGORY_FUEL => 'danger',
                        default => 'gray',
                    }),

                TextColumn::make('presentation')
                    ->label('Presentación')
                    ->placeholder('—'),

                IconColumn::make('is_active')
                    ->label('Activo')
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('category')
                    ->label('Categoría')
                    ->options(Consumable::CATEGORY_LABELS),
                TernaryFilter::make('is_active')
                    ->label('Estado'),
            ])
            ->actions([
                EditAction::make(),
            ]);
    }
}

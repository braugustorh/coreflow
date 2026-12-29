<?php

namespace App\Filament\DrillFlow\Resources\Contractors\Tables;

use App\Models\DrillFlow\Contractor;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;

class ContractorsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('users'))
            ->columns([
                TextColumn::make('code')
                    ->label('Código')
                    ->badge()
                    ->color('warning')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('name')
                    ->label('Empresa Contratista')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('contact_name')
                    ->label('Contacto')
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('contact_email')
                    ->label('Correo')
                    ->placeholder('—')
                    ->searchable(),

                TextColumn::make('users_count')
                    ->label('Usuarios')
                    ->badge()
                    ->color('info')
                    ->sortable(),

                TextColumn::make('shift_hours_scheme')
                    ->label('Esquema Turno')
                    ->formatStateUsing(fn (?string $state): string => Contractor::SHIFT_HOURS_SCHEME_LABELS[$state] ?? 'Flexible (12 h o 14 h)')
                    ->badge()
                    ->color('gray'),

                IconColumn::make('is_active')
                    ->label('Activo')
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                TernaryFilter::make('is_active')
                    ->label('Estado')
                    ->trueLabel('Solo activos')
                    ->falseLabel('Solo inactivos'),
            ])
            ->actions([
                EditAction::make(),
                DeleteAction::make()
                    ->visible(fn (Contractor $record): bool => ($record->users_count ?? $record->users()->count()) === 0),
            ]);
    }
}

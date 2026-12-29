<?php

namespace App\Filament\DrillFlow\Resources\Consumables\Schemas;

use App\Models\DrillFlow\Consumable;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ConsumableForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Datos del Consumible / Aditivo')
                    ->icon('heroicon-o-beaker')
                    ->columns(2)
                    ->schema([
                        TextInput::make('code')
                            ->label('Código')
                            ->required()
                            ->maxLength(20)
                            ->extraInputAttributes(['style' => 'text-transform:uppercase'])
                            ->dehydrateStateUsing(fn ($state): string => strtoupper(trim((string) $state)))
                            ->unique(table: 'df_consumables', column: 'code', ignoreRecord: true),

                        TextInput::make('name')
                            ->label('Nombre del Producto')
                            ->required()
                            ->maxLength(150),

                        Select::make('category')
                            ->label('Categoría')
                            ->options(Consumable::CATEGORY_LABELS)
                            ->default(Consumable::CATEGORY_ADDITIVE)
                            ->required(),

                        TextInput::make('brand')
                            ->label('Marca')
                            ->placeholder('Ej. MayanStar, AMC, KBI')
                            ->nullable()
                            ->maxLength(80),

                        TextInput::make('subcategory')
                            ->label('Tipo / Subcategoría')
                            ->placeholder('Ej. Bentonite, Polymer, Rod Grease')
                            ->nullable()
                            ->maxLength(80),

                        TextInput::make('presentation')
                            ->label('Presentación / Unidad')
                            ->placeholder('Ej. 22.7 kg, 18.9 l, pza')
                            ->nullable()
                            ->maxLength(50),

                        TextInput::make('reference_cost_usd')
                            ->label('Costo Referencial (USD — Solo Interno Torex)')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->nullable()
                            ->visible(fn (): bool => auth()->user()?->isInternalTorex() ?? false),

                        Toggle::make('is_active')
                            ->label('Activo')
                            ->default(true),
                    ]),
            ]);
    }
}

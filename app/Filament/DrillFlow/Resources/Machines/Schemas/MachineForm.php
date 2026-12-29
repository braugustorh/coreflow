<?php

namespace App\Filament\DrillFlow\Resources\Machines\Schemas;

use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rules\Unique;

class MachineForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Datos de la Máquina de Barrenación')
                    ->icon('heroicon-o-cog-6-tooth')
                    ->columns(2)
                    ->schema([
                        Select::make('contractor_id')
                            ->label('Empresa Contratista')
                            ->relationship(
                                name: 'contractor',
                                titleAttribute: 'name',
                                modifyQueryUsing: fn (Builder $query): Builder => $query->where('is_active', true)->orderBy('name'),
                            )
                            ->default(fn () => auth()->user()?->contractor_id)
                            ->visible(fn (): bool => ! (auth()->user()?->isContractor() ?? false))
                            ->searchable()
                            ->preload()
                            ->required(fn (): bool => ! (auth()->user()?->isContractor() ?? false))
                            ->columnSpanFull(),

                        TextInput::make('identifier')
                            ->label('Identificador de Máquina')
                            ->placeholder('Ej. 712, DD-712, MD-04')
                            ->required()
                            ->maxLength(60)
                            ->extraInputAttributes(['style' => 'text-transform:uppercase'])
                            ->dehydrateStateUsing(fn ($state): string => strtoupper(trim((string) $state)))
                            ->unique(
                                table: 'df_machines',
                                column: 'identifier',
                                ignoreRecord: true,
                                modifyRuleUsing: fn (Unique $rule, $get): Unique => $rule->where(
                                    'contractor_id',
                                    $get('contractor_id') ?? auth()->user()?->contractor_id,
                                ),
                            ),

                        TextInput::make('model')
                            ->label('Modelo')
                            ->placeholder('Ej. Boart Longyear LF90, Sandvik DE710')
                            ->nullable()
                            ->maxLength(100),

                        Select::make('drilling_type')
                            ->label('Tipo de Perforación')
                            ->options([
                                'DD' => 'Diamante (DD)',
                                'RC' => 'Circulación Inversa (RC)',
                            ])
                            ->default('DD')
                            ->required(),

                        Toggle::make('is_active')
                            ->label('Máquina Activa')
                            ->default(true),
                    ]),
            ]);
    }
}

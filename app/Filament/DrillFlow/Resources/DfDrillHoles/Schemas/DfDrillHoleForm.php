<?php

namespace App\Filament\DrillFlow\Resources\DfDrillHoles\Schemas;

use App\Models\DrillFlow\DfDrillHole;
use App\Models\DrillHole;
use App\Models\Proyecto;
use App\Models\Sede;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class DfDrillHoleForm
{
    public static function configure(Schema $schema): Schema
    {
        $isInternalTorex = fn (): bool => auth()->user()?->isInternalTorex() ?? false;

        return $schema
            ->components([
                Section::make('Identificación del Barreno')
                    ->icon('heroicon-o-map-pin')
                    ->columns(2)
                    ->schema([
                        TextInput::make('nombre_barreno')
                            ->label('Nombre del Barreno')
                            ->placeholder('Ej. ML25-1189D')
                            ->helperText('Se normaliza automáticamente a mayúsculas y sin espacios.')
                            ->required()
                            ->maxLength(100)
                            ->dehydrateStateUsing(fn ($state): string => DfDrillHole::normalizeHoleName((string) $state))
                            ->unique(table: 'df_drill_holes', column: 'nombre_barreno', ignoreRecord: true),

                        Select::make('sede_id')
                            ->label('Distrito (Sede)')
                            ->options(fn (): array => Sede::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->default(fn (): ?int => Sede::where('name', 'Media Luna')->value('id') ?? Sede::query()->value('id'))
                            ->searchable()
                            ->preload()
                            ->live()
                            ->required(),

                        Select::make('proyecto_id')
                            ->label('Proyecto (Opcional)')
                            ->options(function (Get $get): array {
                                $user = auth()->user();
                                $hasGlobal = $user
                                    && $user->isInternalTorex()
                                    && ((bool) $user->df_all_projects || $user->hasRole(config('filament-shield.super_admin.name', 'super_admin')));
                                $proyectoIds = $user ? $user->accessibleDrillFlowProyectoIds() : collect();

                                return Proyecto::query()
                                    ->when($get('sede_id'), fn (Builder $q, $sedeId) => $q->where('sede_id', $sedeId))
                                    ->when(! $hasGlobal, fn (Builder $q) => $q->whereIn('id', $proyectoIds))
                                    ->orderBy('nombre')
                                    ->pluck('nombre', 'id')
                                    ->all();
                            })
                            ->searchable()
                            ->preload()
                            ->nullable(),

                        Select::make('contractor_id')
                            ->label('Contratista Responsable')
                            ->relationship('contractor', 'name')
                            ->default(fn () => auth()->user()?->contractor_id)
                            ->visible(fn (): bool => ! (auth()->user()?->isContractor() ?? false))
                            ->searchable()
                            ->preload()
                            ->nullable(),

                        Select::make('drilling_type')
                            ->label('Tipo de Barrenación')
                            ->options(DfDrillHole::DRILLING_TYPE_LABELS)
                            ->default('Con'),

                        Select::make('status')
                            ->label('Estatus')
                            ->options(DfDrillHole::STATUS_LABELS)
                            ->default('Prc'),

                        TextInput::make('start_depth')
                            ->label('Profundidad Inicial (m)')
                            ->numeric()
                            ->minValue(0)
                            ->default(0)
                            ->step(0.01),

                        TextInput::make('current_depth')
                            ->label('Metraje Actual Acumulado (m)')
                            ->numeric()
                            ->disabled()
                            ->dehydrated(false)
                            ->helperText('Se actualiza automáticamente a partir de los reportes de turno.'),

                        TextInput::make('planned_depth')
                            ->label('Profundidad Planeada (m)')
                            ->numeric()
                            ->minValue(0)
                            ->nullable(),

                        TextInput::make('planilla')
                            ->label('Planilla / Estación')
                            ->nullable()
                            ->maxLength(100),

                        TextInput::make('dip')
                            ->label('Ángulo / Dip (°)')
                            ->numeric()
                            ->minValue(-90)
                            ->maxValue(90)
                            ->nullable(),

                        TextInput::make('azimuth')
                            ->label('Azimut (°)')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(360)
                            ->nullable(),
                    ]),

                Section::make('Vinculación con CoreFlow (Solo Torex)')
                    ->description('Permite asociar este barreno de DrillFlow con un registro oficial de CoreFlow sin afectar datos en producción.')
                    ->icon('heroicon-o-link')
                    ->visible($isInternalTorex)
                    ->schema([
                        Select::make('coreflow_drill_hole_id')
                            ->label('Barreno en CoreFlow')
                            ->options(fn (): array => DrillHole::query()
                                ->orderBy('nombre_barreno')
                                ->pluck('nombre_barreno', 'id')
                                ->all())
                            ->searchable()
                            ->nullable()
                            ->helperText('Opcional: enlaza el progreso de perforación con el barreno de muestreo en CoreFlow.'),
                    ]),
            ]);
    }
}

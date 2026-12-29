<?php

namespace App\Filament\DrillFlow\Resources\ShiftReports\Schemas;

use App\Models\DrillFlow\Activity;
use App\Models\DrillFlow\Consumable;
use App\Models\DrillFlow\Contractor;
use App\Models\DrillFlow\DfDrillHole;
use App\Models\DrillFlow\Machine;
use App\Models\DrillFlow\ShiftBitUsage;
use App\Models\DrillFlow\ShiftCrewMember;
use App\Models\DrillFlow\ShiftDrillingRun;
use App\Models\DrillFlow\ShiftReport;
use App\Models\Proyecto;
use App\Models\Sede;
use App\Services\DrillFlow\ShiftReportValidationService;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;

class ShiftReportForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                // Banner destacado si el reporte fue rechazado por Torex
                Section::make('Reporte Rechazado — Requiere Corrección')
                    ->description('Revisa las observaciones indicadas por Torex, realiza los ajustes necesarios y vuelve a enviarlo a revisión.')
                    ->icon('heroicon-o-exclamation-triangle')
                    ->visible(fn (?ShiftReport $record): bool => $record?->status === ShiftReport::STATUS_REJECTED && filled($record->validation_notes))
                    ->schema([
                        TextEntry::make('rejection_reason_display')
                            ->label('Motivo del Rechazo')
                            ->state(fn (?ShiftReport $record): string => (string) ($record?->validation_notes ?? ''))
                            ->color('danger'),
                    ])
                    ->columnSpanFull(),

                // 1. Encabezado del Turno y Máquina
                Section::make('1. Datos del Turno y Máquina')
                    ->description('Selecciona fecha, turno y máquina: si esa máquina ya tiene un turno anterior enviado, se precargarán automáticamente sus datos de continuidad (barreno, profundidad inicial, inclinación y medidor de agua). Puedes dar de alta una máquina al vuelo usando "+".')
                    ->icon('heroicon-o-clipboard-document-list')
                    ->columns(3)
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
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('machine_id', null))
                            ->searchable()
                            ->preload()
                            ->required(fn (): bool => ! (auth()->user()?->isContractor() ?? false)),

                        DatePicker::make('report_date')
                            ->label('Fecha')
                            ->default(today())
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->live()
                            ->afterStateUpdated(fn (Get $get, Set $set, string $operation) => self::prefillFromPreviousShift($get, $set, $operation))
                            ->required(),

                        Select::make('shift')
                            ->label('Turno')
                            ->options(ShiftReport::SHIFT_LABELS)
                            ->default(ShiftReport::SHIFT_DIA)
                            ->live()
                            ->afterStateUpdated(fn (Get $get, Set $set, string $operation) => self::prefillFromPreviousShift($get, $set, $operation))
                            ->required(),

                        Select::make('machine_id')
                            ->label('Máquina de Barrenación')
                            ->options(function (Get $get): array {
                                $contractorId = $get('contractor_id') ?? auth()->user()?->contractor_id;

                                return Machine::query()
                                    ->where('is_active', true)
                                    ->when($contractorId, fn (Builder $q) => $q->where('contractor_id', $contractorId))
                                    ->orderBy('identifier')
                                    ->get()
                                    ->mapWithKeys(fn (Machine $machine): array => [
                                        $machine->id => $machine->display_label,
                                    ])
                                    ->all();
                            })
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(fn (Get $get, Set $set, string $operation) => self::prefillFromPreviousShift($get, $set, $operation))
                            ->required()
                            ->createOptionModalHeading('Registrar Nueva Máquina al Vuelo')
                            ->createOptionForm([
                                TextInput::make('identifier')
                                    ->label('Identificador de Máquina')
                                    ->placeholder('Ej. 712, DD-712, MD-04')
                                    ->required()
                                    ->maxLength(60),

                                TextInput::make('model')
                                    ->label('Modelo')
                                    ->placeholder('Ej. Boart Longyear LF90')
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
                            ])
                            ->createOptionUsing(function (array $data, Get $get): int {
                                $contractorId = (int) ($get('contractor_id') ?? auth()->user()?->contractor_id);
                                $identifier = strtoupper(trim((string) $data['identifier']));

                                $machine = Machine::query()->firstOrCreate(
                                    [
                                        'contractor_id' => $contractorId,
                                        'identifier' => $identifier,
                                    ],
                                    [
                                        'model' => filled($data['model'] ?? null) ? trim((string) $data['model']) : null,
                                        'drilling_type' => $data['drilling_type'] ?? 'DD',
                                        'is_active' => true,
                                    ],
                                );

                                return $machine->id;
                            }),

                        Select::make('sede_id')
                            ->label('Distrito (Sede)')
                            ->options(fn (): array => Sede::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->default(fn (): ?int => Sede::where('name', 'Media Luna')->value('id') ?? Sede::query()->value('id'))
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('proyecto_id', null))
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

                        TextInput::make('planilla')
                            ->label('Planilla / Estación')
                            ->placeholder('Ej. EPO1')
                            ->nullable()
                            ->maxLength(100),

                        TextInput::make('dip')
                            ->label('Ángulo / Dip (°)')
                            ->placeholder('Ej. -64')
                            ->numeric()
                            ->minValue(-90)
                            ->maxValue(90)
                            ->step(0.01)
                            ->required(),

                        TextInput::make('azimuth')
                            ->label('Azimut (°)')
                            ->placeholder('Ej. 91')
                            ->numeric()
                            ->minValue(0)
                            ->maxValue(360)
                            ->step(0.01)
                            ->required(),
                    ])
                    ->columnSpanFull(),

                // 2. Perforación, Avance y Casing
                Section::make('2. Perforación y Avance del Barreno')
                    ->description('Registra cada corrida de perforación o casing. Al seleccionar un barreno, "De" se autocompleta con su último avance acumulado. Puedes crear un barreno al vuelo con "+".')
                    ->icon('heroicon-o-arrow-trending-down')
                    ->schema([
                        Repeater::make('drillingRuns')
                            ->label('Corridas de Perforación / Casing')
                            ->relationship('drillingRuns')
                            ->defaultItems(1)
                            ->addActionLabel('Agregar corrida / cambio de medida')
                            ->columns(6)
                            ->schema([
                                Select::make('run_type')
                                    ->label('Tipo')
                                    ->options(ShiftDrillingRun::TYPE_LABELS)
                                    ->default(ShiftDrillingRun::TYPE_DIAMANTE)
                                    ->live()
                                    ->required()
                                    ->columnSpan(1),

                                Select::make('df_drill_hole_id')
                                    ->label('Barreno')
                                    ->options(function (Get $get): array {
                                        $user = auth()->user();
                                        $contractorId = $get('../../contractor_id') ?? $user?->contractor_id;

                                        return DfDrillHole::query()
                                            ->when($user?->isContractor(), function (Builder $q) use ($contractorId): void {
                                                $q->where('contractor_id', $contractorId)
                                                    ->orWhereNull('contractor_id');
                                            })
                                            ->orderBy('nombre_barreno')
                                            ->get()
                                            ->mapWithKeys(fn (DfDrillHole $hole): array => [
                                                $hole->id => "{$hole->nombre_barreno} ({$hole->current_depth} m)",
                                            ])
                                            ->all();
                                    })
                                    ->searchable()
                                    ->preload()
                                    ->live()
                                    ->required()
                                    ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                                        if (! $state) {
                                            return;
                                        }

                                        if ($get('run_type') === ShiftDrillingRun::TYPE_CASING) {
                                            if ($get('from_depth') === null) {
                                                $set('from_depth', 0);
                                            }

                                            return;
                                        }

                                        $hole = DfDrillHole::find($state);
                                        if ($hole) {
                                            $set('from_depth', (float) $hole->current_depth);
                                            $to = $get('to_depth');
                                            if ($to !== null && is_numeric($to)) {
                                                $set('advance', round((float) $to - (float) $hole->current_depth, 2));
                                            }
                                        }
                                    })
                                    ->createOptionModalHeading('Registrar Nuevo Barreno al Vuelo')
                                    ->createOptionForm([
                                        TextInput::make('nombre_barreno')
                                            ->label('Nombre del Barreno')
                                            ->placeholder('Ej. ML25-1189D')
                                            ->helperText('Se normaliza automáticamente sin espacios y en mayúsculas.')
                                            ->required()
                                            ->maxLength(100),

                                        Select::make('sede_id')
                                            ->label('Distrito')
                                            ->options(fn (): array => Sede::query()->orderBy('name')->pluck('name', 'id')->all())
                                            ->default(fn (): ?int => Sede::where('name', 'Media Luna')->value('id') ?? Sede::query()->value('id'))
                                            ->searchable()
                                            ->preload()
                                            ->required(),

                                        Select::make('proyecto_id')
                                            ->label('Proyecto (Opcional)')
                                            ->options(function (): array {
                                                $user = auth()->user();
                                                $hasGlobal = $user
                                                    && $user->isInternalTorex()
                                                    && ((bool) $user->df_all_projects || $user->hasRole(config('filament-shield.super_admin.name', 'super_admin')));
                                                $proyectoIds = $user ? $user->accessibleDrillFlowProyectoIds() : collect();

                                                return Proyecto::query()
                                                    ->when(! $hasGlobal, fn (Builder $q) => $q->whereIn('id', $proyectoIds))
                                                    ->orderBy('nombre')
                                                    ->pluck('nombre', 'id')
                                                    ->all();
                                            })
                                            ->searchable()
                                            ->preload()
                                            ->nullable(),

                                        TextInput::make('start_depth')
                                            ->label('Profundidad Inicial (m)')
                                            ->numeric()
                                            ->minValue(0)
                                            ->default(0)
                                            ->helperText('Normalmente 0.00 m para un barreno nuevo.'),
                                    ])
                                    ->createOptionUsing(function (array $data, Get $get): int {
                                        $user = auth()->user();
                                        $contractorId = $get('../../contractor_id') ?? $user?->contractor_id;
                                        $normalizedName = DfDrillHole::normalizeHoleName((string) $data['nombre_barreno']);
                                        $startDepth = round((float) ($data['start_depth'] ?? 0), 2);

                                        $hole = DfDrillHole::query()->firstOrCreate(
                                            ['nombre_barreno' => $normalizedName],
                                            [
                                                'contractor_id' => $contractorId ?: null,
                                                'sede_id' => (int) $data['sede_id'],
                                                'proyecto_id' => $data['proyecto_id'] ?: null,
                                                'start_depth' => $startDepth,
                                                'current_depth' => $startDepth,
                                                'status' => 'Prc',
                                                'created_by' => $user?->id,
                                            ],
                                        );

                                        return $hole->id;
                                    })
                                    ->columnSpan(2),

                                Select::make('diameter')
                                    ->label('Medida')
                                    ->options(ShiftDrillingRun::DIAMETER_OPTIONS)
                                    ->default('HQ')
                                    ->searchable()
                                    ->required()
                                    ->columnSpan(1),

                                TextInput::make('from_depth')
                                    ->label('De (m)')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                                        $to = $get('to_depth');
                                        if (is_numeric($state) && is_numeric($to)) {
                                            $set('advance', round((float) $to - (float) $state, 2));
                                        }
                                    })
                                    ->required()
                                    ->columnSpan(1),

                                TextInput::make('to_depth')
                                    ->label('A (m)')
                                    ->numeric()
                                    ->minValue(0)
                                    ->step(0.01)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                                        $from = $get('from_depth');
                                        if (is_numeric($from) && is_numeric($state)) {
                                            $set('advance', round((float) $state - (float) $from, 2));
                                        }
                                    })
                                    ->required()
                                    ->columnSpan(1),

                                TextInput::make('advance')
                                    ->label('Total (m)')
                                    ->numeric()
                                    ->readOnly()
                                    ->dehydrated()
                                    ->columnSpan(1),

                                TextInput::make('hole_condition')
                                    ->label('Condición de Barreno')
                                    ->placeholder('Ej. Roca fracturada y compacta')
                                    ->nullable()
                                    ->maxLength(255)
                                    ->columnSpan(2),

                                TextInput::make('water_return_pct')
                                    ->label('% Retorno / Nivel Agua')
                                    ->placeholder('Ej. 100% RETORNO')
                                    ->nullable()
                                    ->maxLength(60)
                                    ->columnSpan(1),

                                TextInput::make('barrel_type')
                                    ->label('Tipo Barril')
                                    ->placeholder('Ej. CONVENCIONAL 5FT')
                                    ->nullable()
                                    ->maxLength(80)
                                    ->columnSpan(1),

                                Toggle::make('is_diameter_change')
                                    ->label('Cambio de medida / Hijo')
                                    ->default(false)
                                    ->columnSpan(1),
                            ]),

                        Repeater::make('casings')
                            ->label('Casing Instalado (Detalle Adicional)')
                            ->relationship('casings')
                            ->defaultItems(0)
                            ->addActionLabel('Registrar casing instalado')
                            ->columns(4)
                            ->schema([
                                Select::make('diameter')
                                    ->label('Medida Casing')
                                    ->options([
                                        'PW' => 'PW',
                                        'HW' => 'HW',
                                        'NW' => 'NW',
                                        'BW' => 'BW',
                                        'PQ' => 'PQ',
                                        'HQ' => 'HQ',
                                    ])
                                    ->required(),

                                TextInput::make('from_depth')
                                    ->label('De (m)')
                                    ->numeric()
                                    ->minValue(0)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                                        $to = $get('to_depth');
                                        if (is_numeric($state) && is_numeric($to)) {
                                            $set('total_length', round((float) $to - (float) $state, 2));
                                        }
                                    })
                                    ->required(),

                                TextInput::make('to_depth')
                                    ->label('A (m)')
                                    ->numeric()
                                    ->minValue(0)
                                    ->live(onBlur: true)
                                    ->afterStateUpdated(function ($state, Get $get, Set $set): void {
                                        $from = $get('from_depth');
                                        if (is_numeric($from) && is_numeric($state)) {
                                            $set('total_length', round((float) $state - (float) $from, 2));
                                        }
                                    })
                                    ->required(),

                                TextInput::make('total_length')
                                    ->label('Total (m)')
                                    ->numeric()
                                    ->readOnly()
                                    ->dehydrated(),
                            ]),

                        Textarea::make('lost_equipment_notes')
                            ->label('Equipo Perdido en el Barreno (Opcional)')
                            ->rows(2)
                            ->nullable(),
                    ])
                    ->columnSpanFull(),

                // 3. Medidor de Flujo de Agua y Combustible
                Section::make('3. Consumo de Agua y Combustible (Diésel)')
                    ->description('Captura las lecturas del medidor en Galones; la conversión a m³ se calcula automáticamente.')
                    ->icon('heroicon-o-beaker')
                    ->columns(3)
                    ->schema([
                        TextInput::make('flowmeter_start_gal')
                            ->label('Flujo Desde (Galones)')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Get $get, Set $set) => self::recalculateWaterFlow($get, $set))
                            ->required(),

                        TextInput::make('flowmeter_end_gal')
                            ->label('Flujo Hasta (Galones)')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->live(onBlur: true)
                            ->afterStateUpdated(fn (Get $get, Set $set) => self::recalculateWaterFlow($get, $set))
                            ->required(),

                        TextInput::make('flowmeter_total_gal')
                            ->label('Total Agua (Galones)')
                            ->numeric()
                            ->readOnly()
                            ->dehydrated(),

                        TextInput::make('flowmeter_start_m3')
                            ->label('Desde (m³)')
                            ->numeric()
                            ->readOnly()
                            ->dehydrated(),

                        TextInput::make('flowmeter_end_m3')
                            ->label('Hasta (m³)')
                            ->numeric()
                            ->readOnly()
                            ->dehydrated(),

                        TextInput::make('flowmeter_total_m3')
                            ->label('Total Agua (m³)')
                            ->numeric()
                            ->readOnly()
                            ->dehydrated(),

                        TextInput::make('diesel_liters')
                            ->label('Litros de Diésel (solo número)')
                            ->numeric()
                            ->minValue(0)
                            ->step(0.01)
                            ->default(0)
                            ->suffix('L')
                            ->required(),
                    ])
                    ->columnSpanFull(),

                // 4. Horas de Actividad del Turno
                Section::make('4. Horas de Actividad del Turno')
                    ->description('Registra las horas dedicadas a cada actividad durante el turno.')
                    ->icon('heroicon-o-clock')
                    ->schema([
                        TextEntry::make('shift_hours_summary')
                            ->label('Resumen de Horas')
                            ->state(function (Get $get): string {
                                $rows = $get('activities') ?? [];
                                $activityIds = collect($rows)->pluck('activity_id')->filter()->unique()->all();
                                $activitiesMap = empty($activityIds)
                                    ? collect()
                                    : Activity::query()->whereIn('id', $activityIds)->pluck('counts_toward_shift_hours', 'id');

                                $total = 0.0;
                                $operational = 0.0;

                                foreach ($rows as $row) {
                                    $hours = is_numeric($row['hours'] ?? null) ? (float) $row['hours'] : 0.0;
                                    $actId = $row['activity_id'] ?? null;

                                    if (! $actId || $hours <= 0) {
                                        continue;
                                    }

                                    $total += $hours;

                                    if ((bool) ($activitiesMap[$actId] ?? true)) {
                                        $operational += $hours;
                                    }
                                }

                                $total = round($total, 2);
                                $operational = round($operational, 2);

                                $contractorId = $get('contractor_id') ?? auth()->user()?->contractor_id;
                                $scheme = $contractorId
                                    ? (Contractor::whereKey($contractorId)->value('shift_hours_scheme') ?? Contractor::SHIFT_HOURS_FLEXIBLE)
                                    : Contractor::SHIFT_HOURS_FLEXIBLE;

                                $validTotal = match ($scheme) {
                                    Contractor::SHIFT_HOURS_EXACT_12 => abs($total - 12.0) <= 0.001,
                                    Contractor::SHIFT_HOURS_EXACT_14 => abs($total - 14.0) <= 0.001,
                                    default => abs($total - 12.0) <= 0.001 || abs($total - 14.0) <= 0.001,
                                };

                                $isValid = $validTotal && $operational <= ShiftReport::REQUIRED_SHIFT_HOURS + 0.001;
                                $statusIcon = $isValid ? '✅' : '⚠️';

                                $expectedLabel = match ($scheme) {
                                    Contractor::SHIFT_HOURS_EXACT_12 => '12.00 h',
                                    Contractor::SHIFT_HOURS_EXACT_14 => '14.00 h',
                                    default => '12.00 h o 14.00 h',
                                };

                                return sprintf('%s Total horas registradas: %.2f h (esperado: %s)', $statusIcon, $total, $expectedLabel);
                            }),

                        Repeater::make('activities')
                            ->label('Desglose de Actividades')
                            ->relationship('activities')
                            ->defaultItems(1)
                            ->addActionLabel('Agregar actividad')
                            ->live()
                            ->columns(4)
                            ->schema([
                                Select::make('activity_id')
                                    ->label('Actividad')
                                    ->options(fn (): array => self::getGroupedActivityOptions())
                                    ->searchable()
                                    ->preload()
                                    ->live()
                                    ->required()
                                    ->columnSpan(2),

                                TextInput::make('hours')
                                    ->label('Horas')
                                    ->numeric()
                                    ->minValue(0.25)
                                    ->maxValue(12)
                                    ->step(0.25)
                                    ->live(onBlur: true)
                                    ->required()
                                    ->columnSpan(1),

                                TextInput::make('notes')
                                    ->label('Detalle (Opcional)')
                                    ->nullable()
                                    ->maxLength(255)
                                    ->columnSpan(1),
                            ]),
                    ])
                    ->columnSpanFull(),

                // 5. Aditivos y Consumibles
                Section::make('5. Aditivos y Consumibles Utilizados')
                    ->description('Selecciona los aditivos del catálogo oficial y la cantidad consumida en el turno.')
                    ->icon('heroicon-o-cube')
                    ->schema([
                        Repeater::make('consumables')
                            ->label('Aditivos / Productos')
                            ->relationship('consumables')
                            ->defaultItems(0)
                            ->addActionLabel('Agregar aditivo / consumible')
                            ->columns(4)
                            ->schema([
                                Select::make('consumable_id')
                                    ->label('Producto')
                                    ->options(fn (): array => Consumable::query()
                                        ->where('is_active', true)
                                        ->whereIn('category', [Consumable::CATEGORY_ADDITIVE, Consumable::CATEGORY_OTHER])
                                        ->orderBy('name')
                                        ->get()
                                        ->mapWithKeys(fn (Consumable $c): array => [$c->id => $c->display_label])
                                        ->all())
                                    ->searchable()
                                    ->preload()
                                    ->required()
                                    ->columnSpan(2),

                                TextInput::make('quantity')
                                    ->label('Cantidad')
                                    ->numeric()
                                    ->minValue(0.01)
                                    ->step(0.01)
                                    ->required()
                                    ->columnSpan(1),

                                TextInput::make('notes')
                                    ->label('Notas (Opcional)')
                                    ->nullable()
                                    ->maxLength(255)
                                    ->columnSpan(1),
                            ]),
                    ])
                    ->columnSpanFull(),

                // 6. Comentarios y Firmas / Responsables
                Section::make('6. Comentarios del Turno y Responsables')
                    ->icon('heroicon-o-chat-bubble-left-ellipsis')
                    ->columns(2)
                    ->schema([
                        Textarea::make('shift_comments')
                            ->label('Comentarios de Turno / Actividad de Turno')
                            ->rows(4)
                            ->nullable()
                            ->columnSpanFull(),

                        TextInput::make('driller_name')
                            ->label('Perforista')
                            ->nullable()
                            ->maxLength(150),

                        TextInput::make('supervisor_name')
                            ->label('Supervisor')
                            ->nullable()
                            ->maxLength(150),
                    ])
                    ->columnSpanFull(),

                // 7. Secciones Opcionales / Colapsables (Cuadrilla, Brocas, Gyro)
                Section::make('Cuadrilla / Personal de Perforación (Opcional)')
                    ->description('Desglose del personal y horas trabajadas en el turno.')
                    ->icon('heroicon-o-user-group')
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        Repeater::make('crewMembers')
                            ->label('Equipo de Perforación')
                            ->relationship('crewMembers')
                            ->defaultItems(0)
                            ->addActionLabel('Agregar integrante')
                            ->columns(3)
                            ->schema([
                                Select::make('role')
                                    ->label('Puesto')
                                    ->options(ShiftCrewMember::ROLE_LABELS)
                                    ->required(),

                                TextInput::make('full_name')
                                    ->label('Nombre Completo')
                                    ->required()
                                    ->maxLength(150),

                                TextInput::make('hours')
                                    ->label('Horas')
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(24)
                                    ->step(0.5)
                                    ->nullable(),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make('Consumo de Brocas, Rimas y Otra Herramienta (Opcional)')
                    ->description('Seguimiento de series de broca, rimas, cajas de madera o unidad vehicular.')
                    ->icon('heroicon-o-wrench-screwdriver')
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        Repeater::make('bitUsages')
                            ->label('Brocas / Herramienta')
                            ->relationship('bitUsages')
                            ->defaultItems(0)
                            ->addActionLabel('Agregar broca / herramienta')
                            ->columns(4)
                            ->schema([
                                Select::make('consumable_id')
                                    ->label('Tipo de Acero / Herramienta')
                                    ->options(fn (): array => Consumable::query()
                                        ->where('is_active', true)
                                        ->where('category', Consumable::CATEGORY_STEEL)
                                        ->orderBy('name')
                                        ->pluck('name', 'id')
                                        ->all())
                                    ->searchable()
                                    ->preload()
                                    ->nullable()
                                    ->columnSpan(2),

                                TextInput::make('serial_number')
                                    ->label('Serie Broca / Rima')
                                    ->placeholder('Ej. 552764 NG9')
                                    ->nullable()
                                    ->maxLength(100),

                                Select::make('diameter')
                                    ->label('Medida')
                                    ->options(ShiftDrillingRun::DIAMETER_OPTIONS)
                                    ->nullable(),

                                TextInput::make('from_depth')
                                    ->label('De (m)')
                                    ->numeric()
                                    ->minValue(0)
                                    ->nullable(),

                                TextInput::make('to_depth')
                                    ->label('A (m)')
                                    ->numeric()
                                    ->minValue(0)
                                    ->nullable(),

                                Select::make('status')
                                    ->label('Estado')
                                    ->options(ShiftBitUsage::STATUS_LABELS)
                                    ->nullable(),

                                TextInput::make('other_tools')
                                    ->label('Otra Herramienta / Vehículo')
                                    ->placeholder('Ej. 7 cajas madera PQ, Unidad CM-08')
                                    ->nullable()
                                    ->maxLength(255),
                            ]),
                    ])
                    ->columnSpanFull(),

                Section::make('Gyro Surveys / Gyro SPT (Opcional)')
                    ->icon('heroicon-o-globe-alt')
                    ->collapsible()
                    ->collapsed()
                    ->columns(2)
                    ->schema([
                        Textarea::make('gyro_surveys')
                            ->label('Gyro Surveys')
                            ->rows(3)
                            ->nullable(),

                        Textarea::make('gyro_spt')
                            ->label('Gyro SPT')
                            ->rows(3)
                            ->nullable(),
                    ])
                    ->columnSpanFull(),
            ]);
    }

    protected static function prefillFromPreviousShift(Get $get, Set $set, string $operation): void
    {
        if ($operation !== 'create') {
            return;
        }

        $machineId = $get('machine_id');
        $rawDate = $get('report_date');
        $shift = $get('shift');

        if (! $machineId || ! $rawDate || ! $shift) {
            return;
        }

        try {
            $reportDate = Carbon::parse($rawDate)->format('Y-m-d');
        } catch (\Throwable) {
            return;
        }

        $user = auth()->user();
        $contractorId = $get('contractor_id') ?? $user?->contractor_id;

        $prefill = app(ShiftReportValidationService::class)->getPrefillDataFromPreviousShift(
            contractorId: $contractorId ? (int) $contractorId : null,
            machineId: (int) $machineId,
            reportDate: $reportDate,
            shift: (string) $shift,
        );

        if (! $prefill) {
            return;
        }

        if ($prefill['sede_id'] !== null) {
            $set('sede_id', $prefill['sede_id']);
        }

        $hasGlobalProjects = $user
            && $user->isInternalTorex()
            && ((bool) $user->df_all_projects || $user->hasRole(config('filament-shield.super_admin.name', 'super_admin')));
        $accessibleProyectoIds = $user ? $user->accessibleDrillFlowProyectoIds() : collect();

        if (
            $prefill['proyecto_id'] !== null
            && ($hasGlobalProjects || $accessibleProyectoIds->contains($prefill['proyecto_id']))
        ) {
            $set('proyecto_id', $prefill['proyecto_id']);
        } else {
            $set('proyecto_id', null);
        }

        $set('planilla', $prefill['planilla']);

        if ($prefill['dip'] !== null) {
            $set('dip', $prefill['dip']);
        }

        if ($prefill['azimuth'] !== null) {
            $set('azimuth', $prefill['azimuth']);
        }

        if ($prefill['flowmeter_start_gal'] !== null) {
            $set('flowmeter_start_gal', $prefill['flowmeter_start_gal']);
            $set('flowmeter_start_m3', $prefill['flowmeter_start_m3']);

            $endGal = $get('flowmeter_end_gal');
            if (is_numeric($endGal)) {
                $totalGal = round((float) $endGal - $prefill['flowmeter_start_gal'], 2);
                $set('flowmeter_total_gal', $totalGal);
                $set('flowmeter_end_m3', round((float) $endGal * ShiftReport::GALLONS_TO_M3, 3));
                $set('flowmeter_total_m3', round($totalGal * ShiftReport::GALLONS_TO_M3, 3));
            }
        }

        if ($prefill['drilling_run'] !== null) {
            $runs = $get('drillingRuns');

            if (is_array($runs) && count($runs) === 1) {
                $firstKey = array_key_first($runs);
                $firstRun = is_array($runs[$firstKey] ?? null) ? $runs[$firstKey] : [];
                $hasUserEnteredToDepth = isset($firstRun['to_depth'])
                    && $firstRun['to_depth'] !== ''
                    && $firstRun['to_depth'] !== null;

                if (! $hasUserEnteredToDepth) {
                    $runs[$firstKey] = array_merge($firstRun, [
                        'run_type' => $prefill['drilling_run']['run_type'],
                        'df_drill_hole_id' => $prefill['drilling_run']['df_drill_hole_id'],
                        'diameter' => $prefill['drilling_run']['diameter'],
                        'from_depth' => $prefill['drilling_run']['from_depth'],
                        'to_depth' => null,
                        'advance' => null,
                    ]);

                    $set('drillingRuns', $runs);
                }
            }
        }

        $details = [];

        if ($prefill['drilling_run'] !== null) {
            $details[] = sprintf(
                'Barreno %s (%s) desde %.2f m',
                $prefill['drilling_run']['hole_name'],
                $prefill['drilling_run']['diameter'],
                $prefill['drilling_run']['from_depth'],
            );
        }

        if ($prefill['flowmeter_start_gal'] !== null) {
            $details[] = 'Flujo desde '.number_format($prefill['flowmeter_start_gal'], 2).' gal';
        }

        $summary = empty($details) ? '' : ': '.implode(' · ', $details).'.';

        Notification::make()
            ->title('Datos de continuidad precargados')
            ->body("Desde turno {$prefill['source_shift_label']} ({$prefill['source_date']}) · Máq. {$prefill['machine_identifier']}{$summary} Puedes modificar cualquier campo si hubo cambios.")
            ->info()
            ->send();
    }

    protected static function recalculateWaterFlow(Get $get, Set $set): void
    {
        $start = $get('flowmeter_start_gal');
        $end = $get('flowmeter_end_gal');

        if (is_numeric($start)) {
            $set('flowmeter_start_m3', round((float) $start * ShiftReport::GALLONS_TO_M3, 3));
        }

        if (is_numeric($end)) {
            $set('flowmeter_end_m3', round((float) $end * ShiftReport::GALLONS_TO_M3, 3));
        }

        if (! is_numeric($start) || ! is_numeric($end)) {
            return;
        }

        $startGal = (float) $start;
        $endGal = (float) $end;
        $totalGal = round($endGal - $startGal, 2);

        $set('flowmeter_total_gal', $totalGal);
        $set('flowmeter_total_m3', round($totalGal * ShiftReport::GALLONS_TO_M3, 3));
    }

    /**
     * @return array<string, array<int, string>>
     */
    protected static function getGroupedActivityOptions(): array
    {
        $grouped = [];

        Activity::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get()
            ->each(function (Activity $activity) use (&$grouped): void {
                $groupLabel = Activity::CATEGORY_LABELS[$activity->category] ?? $activity->category;
                $grouped[$groupLabel][$activity->id] = $activity->display_label;
            });

        return $grouped;
    }
}

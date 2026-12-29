<?php

namespace App\Filament\DrillFlow\Resources\DfDrillHoles\Tables;

use App\Models\DrillFlow\DfDrillHole;
use App\Models\DrillFlow\ShiftReport;
use App\Services\DrillFlow\DrillFlowMetricsService;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DfDrillHolesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('nombre_barreno')
                    ->label('Barreno')
                    ->badge()
                    ->color('primary')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('sede.name')
                    ->label('Distrito')
                    ->sortable()
                    ->toggleable(),

                TextColumn::make('proyecto.nombre')
                    ->label('Proyecto')
                    ->placeholder('Sin proyecto')
                    ->sortable(),

                TextColumn::make('contractor.name')
                    ->label('Contratista')
                    ->badge()
                    ->color('warning')
                    ->placeholder('—')
                    ->visible(fn (): bool => ! (auth()->user()?->isContractor() ?? false)),

                TextColumn::make('current_depth')
                    ->label('Avance Actual')
                    ->formatStateUsing(function (DfDrillHole $record): string {
                        $current = number_format((float) $record->current_depth, 2);
                        if ($record->planned_depth && (float) $record->planned_depth > 0) {
                            $planned = number_format((float) $record->planned_depth, 0);
                            $pct = round(min(100, ((float) $record->current_depth / (float) $record->planned_depth) * 100), 1);

                            return "{$current} / {$planned} m ({$pct}%)";
                        }

                        return "{$current} m";
                    })
                    ->sortable(),

                TextColumn::make('water_accumulated_m3')
                    ->label('Agua Acum.')
                    ->state(fn (DfDrillHole $record): float => app(DrillFlowMetricsService::class)->getDrillHoleSummary($record)['water_m3'])
                    ->numeric(decimalPlaces: 3)
                    ->suffix(' m³'),

                TextColumn::make('diesel_accumulated_l')
                    ->label('Diésel Acum.')
                    ->state(fn (DfDrillHole $record): float => app(DrillFlowMetricsService::class)->getDrillHoleSummary($record)['diesel_liters'])
                    ->numeric(decimalPlaces: 1)
                    ->suffix(' L'),

                TextColumn::make('last_report_info')
                    ->label('Último Reporte')
                    ->state(function (DfDrillHole $record): string {
                        $summary = app(DrillFlowMetricsService::class)->getDrillHoleSummary($record);
                        if (! $summary['last_report_date']) {
                            return 'Sin reportes';
                        }

                        return $summary['last_report_date']->format('d/m/Y').' · '.$summary['last_report_shift'];
                    })
                    ->color(function (DfDrillHole $record): string {
                        $summary = app(DrillFlowMetricsService::class)->getDrillHoleSummary($record);
                        if (! $summary['last_report_date']) {
                            return 'gray';
                        }
                        if ($record->status === 'Prc' && $summary['last_report_date']->lt(now()->subDays(2))) {
                            return 'danger';
                        }

                        return 'success';
                    }),

                TextColumn::make('pending_validation_count')
                    ->label('Por Validar')
                    ->state(fn (DfDrillHole $record): int => app(DrillFlowMetricsService::class)->getDrillHoleSummary($record)['pending_shifts'])
                    ->badge()
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray')
                    ->formatStateUsing(fn (int $state): string => $state > 0 ? "{$state} pend." : 'Al día'),

                TextColumn::make('status')
                    ->label('Estatus')
                    ->formatStateUsing(fn (?string $state): string => DfDrillHole::STATUS_LABELS[$state] ?? ($state ?? '—'))
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'Prc' => 'info',
                        'Com', 'Fin' => 'success',
                        'Abd' => 'danger',
                        'Sby' => 'warning',
                        default => 'gray',
                    }),

                TextColumn::make('coreflowDrillHole.nombre_barreno')
                    ->label('CoreFlow')
                    ->badge()
                    ->color('success')
                    ->placeholder('Sin vincular')
                    ->visible(fn (): bool => auth()->user()?->isInternalTorex() ?? false)
                    ->toggleable(),
            ])
            ->filters([
                Filter::make('report_date_range')
                    ->label('Rango de Fechas de Actividad')
                    ->form([
                        DatePicker::make('date_from')
                            ->label('Desde')
                            ->native(false)
                            ->displayFormat('d/m/Y'),
                        DatePicker::make('date_to')
                            ->label('Hasta')
                            ->native(false)
                            ->displayFormat('d/m/Y'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $from = $data['date_from'] ?? null;
                        $to = $data['date_to'] ?? null;

                        if (! $from && ! $to) {
                            return $query;
                        }

                        return $query->whereHas('drillingRuns.shiftReport', function (Builder $q) use ($from, $to): void {
                            $q->whereIn('status', [ShiftReport::STATUS_SUBMITTED, ShiftReport::STATUS_APPROVED])
                                ->when($from, fn (Builder $sub) => $sub->whereDate('report_date', '>=', $from))
                                ->when($to, fn (Builder $sub) => $sub->whereDate('report_date', '<=', $to));
                        });
                    }),

                SelectFilter::make('contractor_id')
                    ->label('Contratista')
                    ->relationship('contractor', 'name')
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => ! (auth()->user()?->isContractor() ?? false)),

                SelectFilter::make('sede_id')
                    ->label('Distrito')
                    ->relationship('sede', 'name'),

                SelectFilter::make('proyecto_id')
                    ->label('Proyecto')
                    ->relationship('proyecto', 'nombre')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('status')
                    ->label('Estatus')
                    ->options(DfDrillHole::STATUS_LABELS),

                Filter::make('has_pending_reports')
                    ->label('Con reportes por validar')
                    ->query(fn (Builder $query): Builder => $query->whereHas(
                        'drillingRuns.shiftReport',
                        fn (Builder $q) => $q->where('status', ShiftReport::STATUS_SUBMITTED),
                    )),
            ])
            ->actions([
                ViewAction::make()
                    ->label('Seguimiento')
                    ->icon('heroicon-m-chart-bar'),
                EditAction::make(),
            ]);
    }
}

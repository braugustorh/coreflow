<?php

namespace App\Filament\DrillFlow\Resources\DfDrillHoles\RelationManagers;

use App\Filament\DrillFlow\Resources\ShiftReports\Schemas\ShiftReportInfolist;
use App\Models\DrillFlow\ShiftDrillingRun;
use App\Models\DrillFlow\ShiftReport;
use Filament\Actions\Action;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DrillingRunsRelationManager extends RelationManager
{
    protected static string $relationship = 'drillingRuns';

    protected static ?string $title = 'Historial Turno a Turno (Corridas)';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with(['shiftReport.machine', 'shiftReport.contractor'])
                ->join('df_shift_reports', 'df_shift_reports.id', '=', 'df_shift_drilling_runs.shift_report_id')
                ->select('df_shift_drilling_runs.*')
                ->orderByDesc('df_shift_reports.report_date')
                ->orderByRaw("CASE WHEN df_shift_reports.shift = 'NOCHE' THEN 2 WHEN df_shift_reports.shift = 'DIA' THEN 1 ELSE 0 END DESC"))
            ->columns([
                TextColumn::make('shiftReport.report_date')
                    ->label('Fecha')
                    ->date('d/m/Y'),

                TextColumn::make('shiftReport.shift')
                    ->label('Turno')
                    ->badge()
                    ->color(fn (?string $state): string => $state === ShiftReport::SHIFT_DIA ? 'warning' : 'info'),

                TextColumn::make('shiftReport.machine.identifier')
                    ->label('Máquina')
                    ->badge()
                    ->color('primary'),

                TextColumn::make('run_type')
                    ->label('Tipo')
                    ->formatStateUsing(fn (?string $state): string => ShiftDrillingRun::TYPE_LABELS[$state] ?? ($state ?? '—'))
                    ->badge()
                    ->color(fn (?string $state): string => $state === ShiftDrillingRun::TYPE_CASING ? 'gray' : 'success'),

                TextColumn::make('diameter')
                    ->label('Medida'),

                TextColumn::make('from_depth')
                    ->label('De (m)')
                    ->numeric(decimalPlaces: 2),

                TextColumn::make('to_depth')
                    ->label('A (m)')
                    ->numeric(decimalPlaces: 2),

                TextColumn::make('advance')
                    ->label('Avance (m)')
                    ->numeric(decimalPlaces: 2)
                    ->weight('bold'),

                TextColumn::make('shiftReport.flowmeter_total_m3')
                    ->label('Agua Turno (m³)')
                    ->numeric(decimalPlaces: 3)
                    ->placeholder('—'),

                TextColumn::make('shiftReport.diesel_liters')
                    ->label('Diésel Turno (L)')
                    ->numeric(decimalPlaces: 1)
                    ->placeholder('—'),

                TextColumn::make('shiftReport.status')
                    ->label('Estado')
                    ->formatStateUsing(fn (?string $state): string => ShiftReport::STATUS_LABELS[$state] ?? ($state ?? '—'))
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        ShiftReport::STATUS_DRAFT => 'gray',
                        ShiftReport::STATUS_SUBMITTED => 'info',
                        ShiftReport::STATUS_APPROVED => 'success',
                        ShiftReport::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    }),
            ])
            ->filters([
                SelectFilter::make('run_type')
                    ->label('Tipo')
                    ->options(ShiftDrillingRun::TYPE_LABELS),
            ])
            ->actions([
                Action::make('openReport')
                    ->label('Ver Reporte')
                    ->icon('heroicon-m-eye')
                    ->color('gray')
                    ->modalHeading(fn (ShiftDrillingRun $record): string => sprintf(
                        'Reporte de Turno — %s · %s · Máq. %s',
                        $record->shiftReport?->report_date?->format('d/m/Y') ?? '—',
                        ShiftReport::SHIFT_LABELS[$record->shiftReport?->shift ?? ''] ?? ($record->shiftReport?->shift ?? '—'),
                        $record->shiftReport?->machine?->identifier ?? '—',
                    ))
                    ->modalWidth('5xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->schema(fn (ShiftDrillingRun $record, Schema $schema): Schema => ShiftReportInfolist::configure($schema)->record($record->shiftReport)),
            ]);
    }
}

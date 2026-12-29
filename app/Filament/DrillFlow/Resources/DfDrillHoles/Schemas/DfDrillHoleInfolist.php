<?php

namespace App\Filament\DrillFlow\Resources\DfDrillHoles\Schemas;

use App\Models\DrillFlow\DfDrillHole;
use App\Services\DrillFlow\DrillFlowMetricsService;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class DfDrillHoleInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Información General del Barreno')
                    ->icon('heroicon-o-map-pin')
                    ->columns(4)
                    ->schema([
                        TextEntry::make('nombre_barreno')
                            ->label('Barreno')
                            ->badge()
                            ->color('primary'),

                        TextEntry::make('status')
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

                        TextEntry::make('sede.name')
                            ->label('Distrito (Sede)'),

                        TextEntry::make('proyecto.nombre')
                            ->label('Proyecto')
                            ->placeholder('Sin asignar'),

                        TextEntry::make('contractor.name')
                            ->label('Contratista')
                            ->badge()
                            ->color('warning')
                            ->placeholder('—'),

                        TextEntry::make('planilla')
                            ->label('Planilla')
                            ->placeholder('—'),

                        TextEntry::make('dip')
                            ->label('Ángulo (Dip)')
                            ->suffix('°')
                            ->placeholder('—'),

                        TextEntry::make('azimuth')
                            ->label('Azimut')
                            ->suffix('°')
                            ->placeholder('—'),

                        TextEntry::make('drilling_type')
                            ->label('Tipo Barrenación')
                            ->formatStateUsing(fn (?string $state): string => DfDrillHole::DRILLING_TYPE_LABELS[$state] ?? ($state ?? '—')),

                        TextEntry::make('start_depth')
                            ->label('Prof. Inicial')
                            ->suffix(' m'),

                        TextEntry::make('last_report_summary')
                            ->label('Último Turno Reportado')
                            ->state(function (DfDrillHole $record): string {
                                $summary = app(DrillFlowMetricsService::class)->getDrillHoleSummary($record);
                                if (! $summary['last_report_date']) {
                                    return 'Sin reportes enviados';
                                }

                                return $summary['last_report_date']->format('d/m/Y').' · '.$summary['last_report_shift'];
                            }),

                        TextEntry::make('coreflowDrillHole.nombre_barreno')
                            ->label('Vínculo CoreFlow')
                            ->badge()
                            ->color('success')
                            ->placeholder('Sin vincular')
                            ->visible(fn (): bool => auth()->user()?->isInternalTorex() ?? false),
                    ])
                    ->columnSpanFull(),

                Section::make('Aditivos y Consumibles Acumulados')
                    ->description('Total consumido en todos los turnos enviados y validados de este barreno (sin doble conteo).')
                    ->icon('heroicon-o-cube')
                    ->schema([
                        TextEntry::make('consumables_summary')
                            ->hiddenLabel()
                            ->state(function (DfDrillHole $record): array {
                                $items = app(DrillFlowMetricsService::class)->getDrillHoleConsumablesSummary($record);

                                if ($items->isEmpty()) {
                                    return ['Sin consumibles registrados en reportes enviados/validados.'];
                                }

                                return $items->map(function (array $row): string {
                                    $brand = $row['brand'] !== '—' ? " ({$row['brand']})" : '';
                                    $pres = $row['presentation'] !== '—' ? " [{$row['presentation']}]" : '';

                                    return "[{$row['code']}] {$row['name']}{$brand}{$pres}: ".number_format($row['total_quantity'], 2);
                                })->all();
                            })
                            ->listWithLineBreaks()
                            ->bulleted(),
                    ])
                    ->columnSpan(1),

                Section::make('Desglose de Horas por Actividad')
                    ->description('Horas acumuladas por concepto operativo y tiempos no productivos.')
                    ->icon('heroicon-o-clock')
                    ->schema([
                        TextEntry::make('activities_summary')
                            ->hiddenLabel()
                            ->state(function (DfDrillHole $record): array {
                                $items = app(DrillFlowMetricsService::class)->getDrillHoleActivitiesBreakdown($record);

                                if ($items->isEmpty()) {
                                    return ['Sin horas registradas en reportes enviados/validados.'];
                                }

                                return $items->map(function (array $row): string {
                                    $suffix = $row['counts_toward_shift_hours']
                                        ? " ({$row['pct']}%)"
                                        : '';

                                    return "[{$row['code']}] {$row['name']}: ".number_format($row['hours'], 2)." h{$suffix}";
                                })->all();
                            })
                            ->listWithLineBreaks()
                            ->bulleted(),
                    ])
                    ->columnSpan(1),
            ])
            ->columns(2);
    }
}

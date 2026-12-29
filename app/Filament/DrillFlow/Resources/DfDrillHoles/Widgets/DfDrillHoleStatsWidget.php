<?php

namespace App\Filament\DrillFlow\Resources\DfDrillHoles\Widgets;

use App\Models\DrillFlow\DfDrillHole;
use App\Services\DrillFlow\DrillFlowMetricsService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Database\Eloquent\Model;

class DfDrillHoleStatsWidget extends BaseWidget
{
    public ?Model $record = null;

    protected function getStats(): array
    {
        if (! $this->record instanceof DfDrillHole) {
            return [];
        }

        $summary = app(DrillFlowMetricsService::class)->getDrillHoleSummary($this->record);

        $depthLabel = $summary['planned_depth']
            ? sprintf('%.2f / %.2f m (%.1f%%)', $summary['current_depth'], $summary['planned_depth'], $summary['progress_pct'] ?? 0)
            : sprintf('%.2f m', $summary['current_depth']);

        $depthDesc = sprintf(
            'Validados: %.2f m · Pendientes: %.2f m',
            $summary['approved_meters'],
            $summary['pending_meters'],
        );

        return [
            Stat::make('Avance Acumulado', $depthLabel)
                ->description($depthDesc)
                ->descriptionIcon('heroicon-m-arrow-trending-down')
                ->color('primary'),

            Stat::make('Agua Acumulada', number_format($summary['water_m3'], 3).' m³')
                ->description(number_format($summary['water_gal'], 0).' gal en '.$summary['shifts_count'].' turno(s)')
                ->descriptionIcon('heroicon-m-beaker')
                ->color('info'),

            Stat::make('Diésel Acumulado', number_format($summary['diesel_liters'], 1).' L')
                ->description('Promedio: '.number_format($summary['diesel_per_meter'], 2).' L/m perforado')
                ->descriptionIcon('heroicon-m-fire')
                ->color('warning'),

            Stat::make('Eficiencia Operativa', number_format($summary['efficiency_pct'], 1).'%')
                ->description(sprintf(
                    'Prod: %.1fh · No prod: %.1fh · %.2f m/turno',
                    $summary['productive_hours'],
                    $summary['non_productive_hours'],
                    $summary['avg_meters_per_shift'],
                ))
                ->descriptionIcon('heroicon-m-clock')
                ->color($summary['efficiency_pct'] >= 60 ? 'success' : 'warning'),
        ];
    }
}

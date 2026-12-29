<?php

namespace App\Filament\DrillFlow\Widgets;

use App\Filament\DrillFlow\Resources\ShiftReports\ShiftReportResource;
use App\Services\DrillFlow\DrillFlowMetricsService;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

class DrillFlowOverviewWidget extends BaseWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

    protected function getStats(): array
    {
        $user = Auth::user();

        if (! $user) {
            return [];
        }

        $filters = [
            'sede_id' => $this->pageFilters['sede_id'] ?? null,
            'proyecto_id' => $this->pageFilters['proyecto_id'] ?? null,
            'contractor_id' => $this->pageFilters['contractor_id'] ?? null,
            'date_from' => $this->pageFilters['date_from'] ?? null,
            'date_to' => $this->pageFilters['date_to'] ?? null,
            'only_approved' => (bool) ($this->pageFilters['only_approved'] ?? false),
        ];

        $metrics = app(DrillFlowMetricsService::class)->getPeriodDashboardMetrics($user, $filters);

        if ($user->isContractor()) {
            $contractorName = $user->contractor?->name ?? 'Sin empresa asignada';
            $contractorCode = $user->contractor?->code ?? '—';

            return [
                Stat::make('Empresa Contratista', $contractorName)
                    ->description("Código: {$contractorCode} · {$metrics['reports_count']} turno(s) en periodo")
                    ->descriptionIcon('heroicon-m-building-office-2')
                    ->color('warning'),

                Stat::make('Metros Perforados', number_format($metrics['total_meters'], 2).' m')
                    ->description(sprintf(
                        'Validados: %.2f m · Pend: %.2f m',
                        $metrics['approved_meters'],
                        $metrics['pending_meters'],
                    ))
                    ->descriptionIcon('heroicon-m-arrow-trending-down')
                    ->color('primary'),

                Stat::make('Agua / Diésel Acumulado', number_format($metrics['water_m3'], 2).' m³')
                    ->description('Diésel: '.number_format($metrics['diesel_liters'], 1).' L')
                    ->descriptionIcon('heroicon-m-beaker')
                    ->color('info'),

                Stat::make('Reportes Rechazados', (string) $metrics['rejected_count'])
                    ->description($metrics['rejected_count'] > 0 ? 'Requieren corrección y reenvío' : 'Sin observaciones pendientes')
                    ->descriptionIcon('heroicon-m-exclamation-triangle')
                    ->color($metrics['rejected_count'] > 0 ? 'danger' : 'success')
                    ->url(ShiftReportResource::getUrl('index')),
            ];
        }

        return [
            Stat::make('Metros Perforados', number_format($metrics['total_meters'], 2).' m')
                ->description(sprintf(
                    'Validados: %.2f m · Por validar: %.2f m (%d barreno(s))',
                    $metrics['approved_meters'],
                    $metrics['pending_meters'],
                    $metrics['active_holes_count'],
                ))
                ->descriptionIcon('heroicon-m-arrow-trending-down')
                ->color('primary'),

            Stat::make('Agua Acumulada', number_format($metrics['water_m3'], 3).' m³')
                ->description(number_format($metrics['water_gal'], 0).' gal en '.$metrics['reports_count'].' turno(s)')
                ->descriptionIcon('heroicon-m-beaker')
                ->color('info'),

            Stat::make('Diésel Acumulado', number_format($metrics['diesel_liters'], 1).' L')
                ->description('Consumo reportado en el periodo')
                ->descriptionIcon('heroicon-m-fire')
                ->color('warning'),

            Stat::make('Pendientes por Validar', (string) $metrics['pending_validation_count'])
                ->description($metrics['pending_validation_count'] > 0 ? 'Reportes enviados esperando revisión' : 'Bandeja de validación al día')
                ->descriptionIcon('heroicon-m-clipboard-document-check')
                ->color($metrics['pending_validation_count'] > 0 ? 'danger' : 'success')
                ->url(ShiftReportResource::getUrl('index')),
        ];
    }
}

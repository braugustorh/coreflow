<?php

namespace App\Filament\DrillFlow\Widgets;

use App\Services\DrillFlow\DrillFlowMetricsService;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Support\Facades\Auth;

class ActivityHoursDistributionChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected ?string $heading = 'Distribución de Horas del Turno (Top Actividades)';

    protected ?string $description = 'Principales actividades registradas en los turnos del periodo seleccionado.';

    protected ?string $maxHeight = '280px';

    protected static ?int $sort = 3;

    protected function getData(): array
    {
        $user = Auth::user();

        if (! $user) {
            return ['datasets' => [], 'labels' => []];
        }

        $distribution = app(DrillFlowMetricsService::class)->getActivityHoursDistribution($user, [
            'sede_id' => $this->pageFilters['sede_id'] ?? null,
            'proyecto_id' => $this->pageFilters['proyecto_id'] ?? null,
            'contractor_id' => $this->pageFilters['contractor_id'] ?? null,
            'date_from' => $this->pageFilters['date_from'] ?? null,
            'date_to' => $this->pageFilters['date_to'] ?? null,
            'only_approved' => (bool) ($this->pageFilters['only_approved'] ?? false),
        ]);

        return [
            'datasets' => [
                [
                    'label' => 'Horas Efectivas',
                    'data' => $distribution['hours'],
                    'backgroundColor' => [
                        '#0284c7',
                        '#0ea5e9',
                        '#f59e0b',
                        '#10b981',
                        '#ef4444',
                        '#8b5cf6',
                        '#ec4899',
                        '#64748b',
                    ],
                ],
            ],
            'labels' => $distribution['labels'],
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}

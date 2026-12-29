<?php

namespace App\Filament\DrillFlow\Widgets;

use App\Services\DrillFlow\DrillFlowMetricsService;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Illuminate\Support\Facades\Auth;

class DailyDrillingProgressChart extends ChartWidget
{
    use InteractsWithPageFilters;

    protected ?string $heading = 'Avance Diario de Perforación (m)';

    protected ?string $description = 'Metros perforados acumulados por día en el periodo seleccionado.';

    protected ?string $maxHeight = '280px';

    protected static ?int $sort = 2;

    protected function getData(): array
    {
        $user = Auth::user();

        if (! $user) {
            return ['datasets' => [], 'labels' => []];
        }

        $series = app(DrillFlowMetricsService::class)->getDailyDrillingSeries($user, [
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
                    'label' => 'Metros Perforados',
                    'data' => $series['meters'],
                    'backgroundColor' => '#0284c7',
                    'borderColor' => '#0369a1',
                ],
            ],
            'labels' => $series['labels'],
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}

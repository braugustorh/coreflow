<?php

namespace App\Filament\Resources\SummarySamplesResource\Widgets;

use App\Filament\Resources\SummarySamplesResource\Pages\ListSummarySamples;
use App\Models\WorkOrder;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SummarySamplesStatsWidget extends BaseWidget
{
    use InteractsWithPageTable;

    protected ?string $pollingInterval = null;

    protected function getTablePage(): string
    {
        return ListSummarySamples::class;
    }

    protected function getStats(): array
    {
        $records = (clone $this->getPageTableQuery())
            ->setEagerLoads([])
            ->get();

        $total = $records->count();
        $receivedCount = 0;
        $dispatchedCount = 0;
        $pendingCount = 0;
        $releasedCount = 0;
        $discrepancyCount = 0;
        $tatValues = [];

        foreach ($records as $record) {
            /** @var WorkOrder $record */
            $hasReception = ! empty($record->getRawOriginal('reception_date'));
            $hasArchived = (bool) ($record->getAttribute('has_archived_samples') ?? false);
            $hasDispatch = ! empty($record->dispatch_date);

            if ($hasReception) {
                $receivedCount++;
            } elseif ($hasDispatch || $hasArchived) {
                $dispatchedCount++;
            } else {
                $pendingCount++;
            }

            if ($record->status === 'Liberado') {
                $releasedCount++;
            }

            if (
                $record->received_samples_count !== null
                && (int) $record->received_samples_count !== (int) $record->samples_quantity
            ) {
                $discrepancyCount++;
            }

            if ($record->turnaround_time !== null) {
                $tatValues[] = $record->turnaround_time;
            }
        }

        $avgTat = count($tatValues) > 0
            ? round(array_sum($tatValues) / count($tatValues), 1)
            : null;

        $tatDisplay = $avgTat !== null ? "{$avgTat} días" : 'N/D';
        $tatColor = match (true) {
            $avgTat === null => 'gray',
            $avgTat <= 7     => 'success',
            $avgTat <= 15    => 'warning',
            default          => 'danger',
        };

        return [
            Stat::make('Work Orders en Vista', $total)
                ->description("{$dispatchedCount} enviadas • {$pendingCount} pendientes")
                ->descriptionIcon('heroicon-m-briefcase')
                ->color('primary'),

            Stat::make('Recibidas / Liberadas', "{$receivedCount} / {$releasedCount}")
                ->description('Con recepción registrada / Status Liberado')
                ->descriptionIcon('heroicon-m-check-badge')
                ->color('success'),

            Stat::make('Con Discrepancia', $discrepancyCount)
                ->description($discrepancyCount > 0 ? 'Diferencia entre enviadas y recibidas' : 'Sin diferencias detectadas')
                ->descriptionIcon($discrepancyCount > 0 ? 'heroicon-m-exclamation-triangle' : 'heroicon-m-check-circle')
                ->color($discrepancyCount > 0 ? 'danger' : 'success'),

            Stat::make('TAT Promedio', $tatDisplay)
                ->description(count($tatValues) > 0 ? 'Calculado sobre ' . count($tatValues) . ' WOs' : 'Sin fechas de envío')
                ->descriptionIcon('heroicon-m-clock')
                ->color($tatColor),
        ];
    }
}

<?php

namespace App\Filament\Resources\SummarySamplesResource\Pages;

use App\Filament\Resources\SummarySamplesResource;
use App\Filament\Resources\SummarySamplesResource\Widgets\SummarySamplesStatsWidget;
use App\Models\WorkOrder;
use Filament\Pages\Concerns\ExposesTableToWidgets;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;
use ZeeshanTariq\FilamentStickyColumns\Concerns\InteractsWithStickyableColumns;

class ListSummarySamples extends ListRecords
{
    use ExposesTableToWidgets;
    use InteractsWithStickyableColumns;

    protected static string $resource = SummarySamplesResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // No requiere acción de crear individual ya que se sincronizan desde Work Orders
        ];
    }

    protected function getHeaderWidgets(): array
    {
        return [
            SummarySamplesStatsWidget::class,
        ];
    }

    public function getTabs(): array
    {
        return [
            'active' => Tab::make('Activas')
                ->icon('heroicon-o-clipboard-document-list')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('work_orders.is_summary_archived', false))
                ->badge(fn (): int => WorkOrder::withSamples()->where('is_summary_archived', false)->count())
                ->badgeColor('warning'),

            'archived' => Tab::make('Archivadas')
                ->icon('heroicon-o-archive-box')
                ->modifyQueryUsing(fn (Builder $query): Builder => $query->where('work_orders.is_summary_archived', true))
                ->badge(fn (): int => WorkOrder::withSamples()->where('is_summary_archived', true)->count())
                ->badgeColor('success'),
        ];
    }

    /**
     * Expande la tabla al ancho completo de la pantalla (igual que el Monitor de Muestras)
     */
    public function getMaxContentWidth(): Width | string | null
    {
        return Width::Full;
    }
}

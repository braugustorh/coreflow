<?php

namespace App\Filament\DrillFlow\Resources\DfDrillHoles\Pages;

use App\Filament\DrillFlow\Resources\DfDrillHoles\DfDrillHoleResource;
use App\Filament\DrillFlow\Resources\DfDrillHoles\Widgets\DfDrillHoleStatsWidget;
use App\Models\DrillFlow\DfDrillHole;
use App\Models\DrillHole;
use App\Services\DrillFlow\DrillFlowExportService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;

class ViewDfDrillHole extends ViewRecord
{
    protected static string $resource = DfDrillHoleResource::class;

    protected function getHeaderWidgets(): array
    {
        return [
            DfDrillHoleStatsWidget::class,
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportHoleDossier')
                ->label('Exportar Excel')
                ->icon('heroicon-m-arrow-down-tray')
                ->color('success')
                ->modalHeading(fn (): string => "Exportar Expediente: {$this->record->nombre_barreno}")
                ->form([
                    DatePicker::make('date_from')
                        ->label('Fecha Desde (Opcional)')
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->nullable(),

                    DatePicker::make('date_to')
                        ->label('Fecha Hasta (Opcional)')
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->nullable(),
                ])
                ->action(function (array $data) {
                    /** @var DfDrillHole $hole */
                    $hole = $this->record;

                    return app(DrillFlowExportService::class)->downloadDrillHoleDossier(
                        hole: $hole,
                        dateFrom: $data['date_from'] ?? null,
                        dateTo: $data['date_to'] ?? null,
                    );
                }),

            Action::make('linkCoreFlow')
                ->label('Vincular a CoreFlow')
                ->icon('heroicon-m-link')
                ->color('info')
                ->visible(fn (): bool => auth()->user()?->isInternalTorex() ?? false)
                ->form([
                    Select::make('coreflow_drill_hole_id')
                        ->label('Barreno Oficial en CoreFlow')
                        ->options(fn (): array => DrillHole::query()
                            ->orderBy('nombre_barreno')
                            ->pluck('nombre_barreno', 'id')
                            ->all())
                        ->default(fn () => $this->record->coreflow_drill_hole_id)
                        ->searchable()
                        ->nullable(),
                ])
                ->action(function (array $data): void {
                    $this->record->update([
                        'coreflow_drill_hole_id' => $data['coreflow_drill_hole_id'] ?: null,
                    ]);

                    Notification::make()
                        ->title('Vínculo con CoreFlow actualizado')
                        ->success()
                        ->send();

                    $this->refreshFormData(['coreflow_drill_hole_id']);
                }),

            EditAction::make()
                ->visible(fn (): bool => auth()->user()?->can('update', $this->record) ?? false),
        ];
    }
}

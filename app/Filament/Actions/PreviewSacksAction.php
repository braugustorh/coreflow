<?php

namespace App\Filament\Actions;

use App\Models\WorkOrder;
use App\Services\SackFormGeneratorService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;

class PreviewSacksAction
{
    /**
     * Construye la acción "Costales" para el Monitor de Muestreo:
     * abre un modal con la vista previa visual del acomodo de costales (paridad 1:1 con el PDF)
     * y expone un botón para exportar el formato oficial en Excel (.xlsx).
     */
    public static function make(): Action
    {
        return Action::make('preview_sacks')
            ->label('Costales')
            ->icon('heroicon-o-table-cells')
            ->color('info')
            ->modalHeading(fn (WorkOrder $record): string => "Acomodo de Costales — WO {$record->work_order_code}")
            ->modalDescription('Vista previa del empaque calculado con las mismas reglas del formato PDF. Puedes descargar el archivo oficial en Excel desde aquí.')
            ->modalWidth(Width::SixExtraLarge)
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalContent(function (WorkOrder $record, SackFormGeneratorService $service) {
                try {
                    $data = $service->preparePreviewData($record);

                    return view('filament.components.sacks-preview', $data);
                } catch (\Throwable $e) {
                    return view('filament.components.sacks-preview', [
                        'workOrder'    => $record,
                        'error'        => $e->getMessage(),
                        'previewSacks' => [],
                    ]);
                }
            })
            ->modalSubmitAction(function (Action $action, WorkOrder $record) {
                if (! $record->drillHoleSamples()->exists()) {
                    return false;
                }

                return $action
                    ->label('Exportar a Excel')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success');
            })
            ->modalCancelActionLabel('Cerrar')
            ->action(function (WorkOrder $record, SackFormGeneratorService $service) {
                try {
                    return $service->generate($record);
                } catch (\Throwable $e) {
                    Notification::make()
                        ->title('Error al exportar Costales')
                        ->body($e->getMessage())
                        ->danger()
                        ->persistent()
                        ->send();

                    return null;
                }
            });
    }
}

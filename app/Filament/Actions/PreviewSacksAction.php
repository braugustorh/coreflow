<?php

namespace App\Filament\Actions;

use App\Models\WorkOrder;
use App\Models\WorkOrderSackItem;
use App\Services\SackFormGeneratorService;
use App\Services\SackLayoutImportService;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Storage;

class PreviewSacksAction
{
    /**
     * Construye la acción "Costales" para el Monitor de Muestreo:
     * abre un modal con la vista previa visual del acomodo de costales,
     * permite exportar el formato oficial en Excel (.xlsx), importar el acomodo
     * físico real desde Excel y restablecer el cálculo automático.
     */
    public static function make(): Action
    {
        return Action::make('preview_sacks')
            ->label('Costales')
            ->icon('heroicon-o-table-cells')
            ->color('info')
            ->modalHeading(fn (WorkOrder $record): string => "Acomodo de Costales — WO {$record->work_order_code}")
            ->modalDescription('Vista previa del empaque de costales. Puedes exportar el formato oficial en Excel o importar un acomodo físico ajustado.')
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
            ->extraModalFooterActions([
                Action::make('import_sacks')
                    ->label(fn (WorkOrder $record): string => WorkOrderSackItem::where('work_order_id', $record->id)->exists()
                        ? 'Reimportar Acomodo'
                        : 'Importar Acomodo')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('warning')
                    ->visible(fn (WorkOrder $record): bool => $record->drillHoleSamples()->exists())
                    ->disabled(fn (WorkOrder $record): bool => ! $record->userCanModifySackLayout())
                    ->tooltip(fn (WorkOrder $record): ?string => $record->getSackLayoutLockReason())
                    ->modalHeading(fn (WorkOrder $record): string => "Importar Acomodo de Costales — WO {$record->work_order_code}")
                    ->modalDescription('Sube la plantilla oficial en Excel (.xlsx). El sistema analizará todo el archivo de inmediato y te mostrará un resumen completo antes de guardar.')
                    ->modalWidth(Width::ThreeExtraLarge)
                    ->stickyModalHeader()
                    ->stickyModalFooter()
                    ->modalSubmitAction(function (Action $action, $livewire) {
                        $report = null;
                        if (is_object($livewire) && property_exists($livewire, 'mountedActions') && is_array($livewire->mountedActions) && ! empty($livewire->mountedActions)) {
                            $lastMounted = end($livewire->mountedActions);
                            if (is_array($lastMounted)) {
                                $report = $lastMounted['data']['analysis_report'] ?? null;
                            }
                        }

                        if (is_array($report) && empty($report['is_valid'])) {
                            return $action
                                ->label('Corrige los errores para guardar')
                                ->icon('heroicon-o-exclamation-triangle')
                                ->color('gray')
                                ->disabled()
                                ->tooltip('El archivo contiene errores bloqueantes. Revisa el diagnóstico arriba y carga el Excel corregido.');
                        }

                        return $action
                            ->label('Guardar Acomodo Real')
                            ->icon('heroicon-o-check')
                            ->color('success');
                    })
                    ->form([
                        Hidden::make('analysis_report')
                            ->dehydrated(false),

                        FileUpload::make('file')
                            ->label('Archivo Excel de Costales (.xlsx, .xls)')
                            ->disk('local')
                            ->directory('imports/sack_layouts')
                            ->acceptedFileTypes([
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/vnd.ms-excel',
                            ])
                            ->live()
                            ->afterStateUpdated(function ($state, Set $set, WorkOrder $record, SackLayoutImportService $importService): void {
                                if (empty($state)) {
                                    $set('analysis_report', null);
                                    return;
                                }

                                $fullPath = $importService->resolveUploadedFilePath($state);
                                if (! $fullPath) {
                                    $set('analysis_report', null);
                                    return;
                                }

                                $analysis = $importService->analyzeExcel($record, $fullPath, auth()->user());
                                $set('analysis_report', $importService->extractLivewireSafeReport($analysis));
                            })
                            ->required(),

                        Placeholder::make('diagnostic_panel')
                            ->hiddenLabel()
                            ->visible(fn (Get $get): bool => filled($get('analysis_report')))
                            ->content(fn (Get $get) => view('filament.components.sack-import-diagnostic', [
                                'report' => $get('analysis_report'),
                            ])),
                    ])
                    ->action(function (array $data, WorkOrder $record, SackLayoutImportService $importService): void {
                        $relativePath = $data['file'] ?? null;
                        $fullPath     = $importService->resolveUploadedFilePath($relativePath) ?? '';

                        try {
                            $result = $importService->importFromExcel($record, $fullPath, auth()->user());

                            if (! empty($result['warnings'])) {
                                Notification::make()
                                    ->title('Acomodo importado con advertencias de peso')
                                    ->body(
                                        "Se registraron {$result['total_sacks']} costales ({$result['total_samples']} muestras). "
                                        . 'Revisar sobrepeso: ' . implode(' · ', $result['warnings'])
                                    )
                                    ->warning()
                                    ->persistent()
                                    ->send();
                            } else {
                                Notification::make()
                                    ->title('Acomodo real importado')
                                    ->body("Se guardaron {$result['total_sacks']} costales ({$result['total_samples']} muestras) para la WO {$record->work_order_code}.")
                                    ->success()
                                    ->send();
                            }
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title('No se pudo importar el acomodo')
                                ->body($e->getMessage())
                                ->danger()
                                ->persistent()
                                ->send();
                        } finally {
                            if (is_string($relativePath) && $relativePath !== '' && Storage::disk('local')->exists($relativePath)) {
                                Storage::disk('local')->delete($relativePath);
                            }
                        }
                    }),

                Action::make('reset_sacks')
                    ->label('Restablecer Automático')
                    ->icon('heroicon-o-arrow-path')
                    ->color('gray')
                    ->visible(fn (WorkOrder $record): bool => WorkOrderSackItem::where('work_order_id', $record->id)->exists()
                        && $record->userCanModifySackLayout())
                    ->requiresConfirmation()
                    ->modalHeading(fn (WorkOrder $record): string => "Restablecer Acomodo Automático — WO {$record->work_order_code}")
                    ->modalDescription('Se eliminará el acomodo importado manualmente y la plataforma volverá a calcular los costales de forma automática.')
                    ->modalSubmitActionLabel('Sí, restablecer')
                    ->action(function (WorkOrder $record, SackLayoutImportService $importService): void {
                        try {
                            $importService->resetLayout($record, auth()->user());

                            Notification::make()
                                ->title('Acomodo restablecido')
                                ->body("La WO {$record->work_order_code} volvió al acomodo automático calculado.")
                                ->success()
                                ->send();
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title('No se pudo restablecer el acomodo')
                                ->body($e->getMessage())
                                ->danger()
                                ->persistent()
                                ->send();
                        }
                    }),
            ])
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

<?php

namespace App\Filament\DrillFlow\Resources\ShiftReports\Pages;

use App\Filament\DrillFlow\Resources\ShiftReports\ShiftReportResource;
use App\Models\DrillFlow\ShiftReport;
use App\Services\DrillFlow\ShiftReportTemplateExporter;
use App\Services\DrillFlow\ShiftReportValidationService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class EditShiftReport extends EditRecord
{
    protected static string $resource = ShiftReportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadExcel')
                ->label('Descargar Boleta (Excel)')
                ->icon('heroicon-m-arrow-down-tray')
                ->color('gray')
                ->visible(fn (): bool => auth()->user()?->can('view', $this->record) ?? false)
                ->action(function () {
                    abort_unless(auth()->user()?->can('view', $this->record) ?? false, 403);

                    try {
                        return app(ShiftReportTemplateExporter::class)->downloadSingleShift($this->record);
                    } catch (RuntimeException $e) {
                        Notification::make()
                            ->title('No se pudo generar la boleta Excel')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return null;
                    }
                }),

            Action::make('submitReport')
                ->label(fn (): string => $this->record->status === ShiftReport::STATUS_REJECTED
                    ? 'Reenviar a Revisión'
                    : 'Enviar a Revisión')
                ->icon('heroicon-m-paper-airplane')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Enviar Reporte a Revisión')
                ->modalDescription('Se guardarán tus cambios y se validarán las horas del turno, continuidad del barreno, flujo de agua, diésel y no duplicidad. Una vez enviado no podrás editarlo.')
                ->visible(fn (): bool => $this->record->isEditableByContractor())
                ->action(function (): void {
                    $this->save(shouldRedirect: false);

                    try {
                        app(ShiftReportValidationService::class)->submit($this->record->refresh());

                        Notification::make()
                            ->title('Reporte enviado a revisión')
                            ->body('El reporte superó todas las validaciones y fue enviado a Torex.')
                            ->success()
                            ->send();

                        $this->redirect(ShiftReportResource::getUrl('index'));
                    } catch (ValidationException $e) {
                        $messages = collect($e->errors())->flatten()->implode("\n• ");

                        Notification::make()
                            ->title('Corrige los siguientes puntos antes de enviar')
                            ->body("• {$messages}")
                            ->danger()
                            ->persistent()
                            ->send();
                    }
                }),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $user = auth()->user();

        if ($user?->isContractor()) {
            $data['contractor_id'] = $user->contractor_id;
        }

        // Mantener estado actual; las transiciones solo ocurren por acciones explícitas
        $data['status'] = $this->record->status;

        return $data;
    }

    protected function beforeSave(): void
    {
        $state = $this->form->getRawState();
        $holeIds = collect($state['drillingRuns'] ?? [])
            ->pluck('df_drill_hole_id')
            ->filter()
            ->all();

        $errors = app(ShiftReportValidationService::class)->validateUniqueness(
            machineId: isset($state['machine_id']) ? (int) $state['machine_id'] : null,
            reportDate: $state['report_date'] ?? null,
            shift: $state['shift'] ?? null,
            drillHoleIds: $holeIds,
            ignoreReportId: $this->record->id,
        );

        if (! empty($errors)) {
            Notification::make()
                ->title('Reporte duplicado detectado')
                ->body('• '.implode("\n• ", $errors))
                ->danger()
                ->persistent()
                ->send();

            $this->halt();
        }
    }
}

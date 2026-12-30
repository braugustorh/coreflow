<?php

namespace App\Filament\DrillFlow\Resources\ShiftReports\Pages;

use App\Filament\DrillFlow\Resources\ShiftReports\ShiftReportResource;
use App\Models\DrillFlow\ShiftReport;
use App\Services\DrillFlow\ShiftReportTemplateExporter;
use App\Services\DrillFlow\ShiftReportValidationService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use RuntimeException;

class ViewShiftReport extends ViewRecord
{
    protected static string $resource = ShiftReportResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadExcel')
                ->label('Descargar Boleta (Excel)')
                ->icon('heroicon-m-arrow-down-tray')
                ->color('success')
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

            Action::make('downloadDailyExcel')
                ->label('Descargar Día + Noche (Excel)')
                ->icon('heroicon-m-document-duplicate')
                ->color('info')
                ->visible(function (): bool {
                    if (! (auth()->user()?->can('view', $this->record) ?? false)) {
                        return false;
                    }

                    $sibling = app(ShiftReportTemplateExporter::class)->findSiblingReport($this->record);

                    return $sibling !== null && (auth()->user()?->can('view', $sibling) ?? false);
                })
                ->action(function () {
                    abort_unless(auth()->user()?->can('view', $this->record) ?? false, 403);

                    $exporter = app(ShiftReportTemplateExporter::class);
                    $sibling = $exporter->findSiblingReport($this->record);
                    if ($sibling && ! (auth()->user()?->can('view', $sibling) ?? false)) {
                        $sibling = null;
                    }

                    try {
                        return $exporter->downloadDailyPair($this->record, $sibling);
                    } catch (RuntimeException $e) {
                        Notification::make()
                            ->title('No se pudo generar la boleta Excel')
                            ->body($e->getMessage())
                            ->danger()
                            ->send();

                        return null;
                    }
                }),

            EditAction::make()
                ->visible(fn (): bool => auth()->user()?->can('update', $this->record) ?? false),

            Action::make('approveReport')
                ->label('Validar Reporte')
                ->icon('heroicon-m-check-badge')
                ->color('success')
                ->form([
                    Textarea::make('validation_notes')
                        ->label('Comentarios de validación (Opcional)')
                        ->rows(2)
                        ->nullable(),
                ])
                ->visible(fn (): bool => $this->record->status === ShiftReport::STATUS_SUBMITTED
                    && (auth()->user()?->can('validateReport', $this->record) ?? false))
                ->action(function (array $data): void {
                    app(ShiftReportValidationService::class)->approve(
                        $this->record,
                        auth()->user(),
                        $data['validation_notes'] ?? null,
                    );

                    Notification::make()
                        ->title('Reporte validado')
                        ->body('El reporte quedó validado y bloqueado para edición del contratista.')
                        ->success()
                        ->send();

                    $this->refreshFormData(['status', 'validation_notes', 'validated_at', 'validated_by']);
                }),

            Action::make('rejectReport')
                ->label('Rechazar Reporte')
                ->icon('heroicon-m-x-circle')
                ->color('danger')
                ->form([
                    Textarea::make('validation_notes')
                        ->label('Motivo del rechazo')
                        ->helperText('Explica claramente qué debe corregir el contratista antes de reenviar.')
                        ->required()
                        ->rows(3),
                ])
                ->visible(fn (): bool => $this->record->status === ShiftReport::STATUS_SUBMITTED
                    && (auth()->user()?->can('validateReport', $this->record) ?? false))
                ->action(function (array $data): void {
                    app(ShiftReportValidationService::class)->reject(
                        $this->record,
                        auth()->user(),
                        (string) $data['validation_notes'],
                    );

                    Notification::make()
                        ->title('Reporte rechazado')
                        ->body('El reporte fue devuelto al contratista con el motivo indicado.')
                        ->warning()
                        ->send();

                    $this->refreshFormData(['status', 'validation_notes', 'validated_at', 'validated_by']);
                }),
        ];
    }
}

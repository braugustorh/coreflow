<?php

namespace App\Filament\DrillFlow\Resources\ShiftReports\Tables;

use App\Filament\DrillFlow\Resources\ShiftReports\Schemas\ShiftReportInfolist;
use App\Models\DrillFlow\ShiftReport;
use App\Services\DrillFlow\ShiftReportTemplateExporter;
use App\Services\DrillFlow\ShiftReportValidationService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ShiftReportsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('report_date', 'desc')
            ->recordUrl(null)
            ->recordAction('previewReport')
            ->columns([
                TextColumn::make('report_date')
                    ->label('Fecha')
                    ->date('d/m/Y')
                    ->sortable(),

                TextColumn::make('shift')
                    ->label('Turno')
                    ->formatStateUsing(fn (?string $state): string => ShiftReport::SHIFT_LABELS[$state] ?? ($state ?? '—'))
                    ->badge()
                    ->color(fn (?string $state): string => $state === ShiftReport::SHIFT_DIA ? 'warning' : 'info')
                    ->sortable(),

                TextColumn::make('contractor.name')
                    ->label('Contratista')
                    ->badge()
                    ->color('gray')
                    ->visible(fn (): bool => ! (auth()->user()?->isContractor() ?? false))
                    ->searchable()
                    ->sortable(),

                TextColumn::make('machine.identifier')
                    ->label('Máquina')
                    ->badge()
                    ->color('primary')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('drill_holes_summary')
                    ->label('Barreno(s)')
                    ->state(fn (ShiftReport $record): array => $record->drillingRuns
                        ->pluck('drillHole.nombre_barreno')
                        ->filter()
                        ->unique()
                        ->values()
                        ->all())
                    ->badge()
                    ->color('info')
                    ->placeholder('Sin perforación'),

                TextColumn::make('total_drilled_meters')
                    ->label('Avance')
                    ->state(fn (ShiftReport $record): float => $record->total_drilled_meters)
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' m'),

                TextColumn::make('total_reported_hours')
                    ->label('Horas Boleta')
                    ->state(fn (ShiftReport $record): float => $record->total_reported_hours)
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' h'),

                TextColumn::make('effective_shift_hours')
                    ->label('Horas Operativas')
                    ->state(fn (ShiftReport $record): float => $record->effective_shift_hours)
                    ->numeric(decimalPlaces: 2)
                    ->suffix(' h')
                    ->color('info')
                    ->visible(fn (): bool => auth()->user()?->isInternalTorex() ?? false),

                TextColumn::make('status')
                    ->label('Estado')
                    ->formatStateUsing(fn (?string $state): string => ShiftReport::STATUS_LABELS[$state] ?? ($state ?? '—'))
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        ShiftReport::STATUS_DRAFT => 'gray',
                        ShiftReport::STATUS_SUBMITTED => 'info',
                        ShiftReport::STATUS_APPROVED => 'success',
                        ShiftReport::STATUS_REJECTED => 'danger',
                        default => 'gray',
                    })
                    ->sortable(),

                TextColumn::make('validation_notes')
                    ->label('Observaciones')
                    ->limit(40)
                    ->tooltip(fn (ShiftReport $record): ?string => $record->validation_notes)
                    ->placeholder('—')
                    ->toggleable(),
            ])
            ->filters([
                Filter::make('report_date_range')
                    ->label('Rango de Fechas')
                    ->form([
                        DatePicker::make('date_from')
                            ->label('Desde')
                            ->native(false)
                            ->displayFormat('d/m/Y'),
                        DatePicker::make('date_to')
                            ->label('Hasta')
                            ->native(false)
                            ->displayFormat('d/m/Y'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['date_from'] ?? null, fn (Builder $q, $date) => $q->whereDate('report_date', '>=', $date))
                            ->when($data['date_to'] ?? null, fn (Builder $q, $date) => $q->whereDate('report_date', '<=', $date));
                    }),

                SelectFilter::make('contractor_id')
                    ->label('Contratista')
                    ->relationship('contractor', 'name')
                    ->searchable()
                    ->preload()
                    ->visible(fn (): bool => ! (auth()->user()?->isContractor() ?? false)),

                SelectFilter::make('proyecto_id')
                    ->label('Proyecto')
                    ->relationship('proyecto', 'nombre')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('machine_id')
                    ->label('Máquina')
                    ->relationship('machine', 'identifier')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('status')
                    ->label('Estado')
                    ->options(ShiftReport::STATUS_LABELS),

                SelectFilter::make('shift')
                    ->label('Turno')
                    ->options(ShiftReport::SHIFT_LABELS),
            ])
            ->actions([
                Action::make('previewReport')
                    ->label('Ver')
                    ->icon('heroicon-m-eye')
                    ->color('gray')
                    ->modalHeading(fn (ShiftReport $record): string => sprintf(
                        'Reporte de Turno — %s · %s · Máq. %s',
                        $record->report_date?->format('d/m/Y') ?? '—',
                        ShiftReport::SHIFT_LABELS[$record->shift] ?? $record->shift,
                        $record->machine?->identifier ?? '—',
                    ))
                    ->modalWidth('5xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->extraModalFooterActions(fn (Action $action): array => [
                        Action::make('downloadExcelFromPreview')
                            ->label('Descargar Boleta (Excel)')
                            ->icon('heroicon-m-arrow-down-tray')
                            ->color('success')
                            ->visible(function () use ($action): bool {
                                $record = $action->getRecord();

                                return $record instanceof ShiftReport
                                    && (auth()->user()?->can('view', $record) ?? false);
                            })
                            ->action(function () use ($action) {
                                $record = $action->getRecord();
                                abort_unless($record instanceof ShiftReport && (auth()->user()?->can('view', $record) ?? false), 403);

                                try {
                                    return app(ShiftReportTemplateExporter::class)->downloadSingleShift($record);
                                } catch (RuntimeException $e) {
                                    Notification::make()
                                        ->title('No se pudo generar la boleta Excel')
                                        ->body($e->getMessage())
                                        ->danger()
                                        ->send();

                                    return null;
                                }
                            }),

                        Action::make('downloadDailyPairFromPreview')
                            ->label('Descargar Día + Noche (Excel)')
                            ->icon('heroicon-m-document-duplicate')
                            ->color('info')
                            ->visible(function () use ($action): bool {
                                $record = $action->getRecord();
                                if (! $record instanceof ShiftReport || ! (auth()->user()?->can('view', $record) ?? false)) {
                                    return false;
                                }

                                $sibling = app(ShiftReportTemplateExporter::class)->findSiblingReport($record);

                                return $sibling !== null && (auth()->user()?->can('view', $sibling) ?? false);
                            })
                            ->action(function () use ($action) {
                                $record = $action->getRecord();
                                abort_unless($record instanceof ShiftReport && (auth()->user()?->can('view', $record) ?? false), 403);

                                $exporter = app(ShiftReportTemplateExporter::class);
                                $sibling = $exporter->findSiblingReport($record);
                                if ($sibling && ! (auth()->user()?->can('view', $sibling) ?? false)) {
                                    $sibling = null;
                                }

                                try {
                                    return $exporter->downloadDailyPair($record, $sibling);
                                } catch (RuntimeException $e) {
                                    Notification::make()
                                        ->title('No se pudo generar la boleta Excel')
                                        ->body($e->getMessage())
                                        ->danger()
                                        ->send();

                                    return null;
                                }
                            }),
                    ])
                    ->schema(fn (): array => ShiftReportInfolist::components()),

                Action::make('downloadExcel')
                    ->label('Boleta Excel')
                    ->icon('heroicon-m-arrow-down-tray')
                    ->color('success')
                    ->tooltip('Descargar boleta de este turno en formato Excel (.xlsx)')
                    ->visible(fn (ShiftReport $record): bool => auth()->user()?->can('view', $record) ?? false)
                    ->action(function (ShiftReport $record) {
                        abort_unless(auth()->user()?->can('view', $record) ?? false, 403);

                        try {
                            return app(ShiftReportTemplateExporter::class)->downloadSingleShift($record);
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
                    ->visible(fn (ShiftReport $record): bool => auth()->user()?->can('update', $record) ?? false),

                Action::make('submitReport')
                    ->label('Enviar')
                    ->icon('heroicon-m-paper-airplane')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Enviar Reporte a Revisión')
                    ->modalDescription('Se validarán las horas del turno, la continuidad de barrenación, agua/diésel y no duplicidad. Una vez enviado no podrás editarlo salvo que Torex lo rechace.')
                    ->visible(fn (ShiftReport $record): bool => $record->isEditableByContractor()
                        && (auth()->user()?->can('update', $record) ?? false))
                    ->action(function (ShiftReport $record): void {
                        try {
                            app(ShiftReportValidationService::class)->submit($record);

                            Notification::make()
                                ->title('Reporte enviado a revisión')
                                ->body('El reporte superó todas las validaciones y fue enviado a Torex.')
                                ->success()
                                ->send();
                        } catch (ValidationException $e) {
                            $messages = collect($e->errors())->flatten()->implode("\n• ");

                            Notification::make()
                                ->title('No se pudo enviar el reporte')
                                ->body("• {$messages}")
                                ->danger()
                                ->persistent()
                                ->send();
                        }
                    }),

                Action::make('approveReport')
                    ->label('Validar')
                    ->icon('heroicon-m-check-badge')
                    ->color('success')
                    ->form([
                        Textarea::make('validation_notes')
                            ->label('Comentarios de validación (Opcional)')
                            ->rows(2)
                            ->nullable(),
                    ])
                    ->visible(fn (ShiftReport $record): bool => $record->status === ShiftReport::STATUS_SUBMITTED
                        && (auth()->user()?->can('validateReport', $record) ?? false))
                    ->action(function (ShiftReport $record, array $data): void {
                        app(ShiftReportValidationService::class)->approve(
                            $record,
                            auth()->user(),
                            $data['validation_notes'] ?? null,
                        );

                        Notification::make()
                            ->title('Reporte validado')
                            ->body('El reporte quedó validado y bloqueado para edición del contratista.')
                            ->success()
                            ->send();
                    }),

                Action::make('rejectReport')
                    ->label('Rechazar')
                    ->icon('heroicon-m-x-circle')
                    ->color('danger')
                    ->form([
                        Textarea::make('validation_notes')
                            ->label('Motivo del rechazo')
                            ->helperText('Explica claramente qué debe corregir el contratista antes de reenviar.')
                            ->required()
                            ->rows(3),
                    ])
                    ->visible(fn (ShiftReport $record): bool => $record->status === ShiftReport::STATUS_SUBMITTED
                        && (auth()->user()?->can('validateReport', $record) ?? false))
                    ->action(function (ShiftReport $record, array $data): void {
                        app(ShiftReportValidationService::class)->reject(
                            $record,
                            auth()->user(),
                            (string) $data['validation_notes'],
                        );

                        Notification::make()
                            ->title('Reporte rechazado')
                            ->body('El contratista fue notificado y podrá corregir y reenviar el reporte.')
                            ->warning()
                            ->send();
                    }),
            ]);
    }
}

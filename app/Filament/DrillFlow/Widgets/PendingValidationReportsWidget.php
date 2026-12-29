<?php

namespace App\Filament\DrillFlow\Widgets;

use App\Filament\DrillFlow\Resources\ShiftReports\Schemas\ShiftReportInfolist;
use App\Models\DrillFlow\ShiftReport;
use App\Services\DrillFlow\DrillFlowMetricsService;
use App\Services\DrillFlow\ShiftReportValidationService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class PendingValidationReportsWidget extends BaseWidget
{
    use InteractsWithPageFilters;

    protected static ?int $sort = 4;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Reportes Pendientes de Validación (Torex)';

    public static function canView(): bool
    {
        $user = Auth::user();

        if (! $user || $user->isContractor()) {
            return false;
        }

        return $user->hasAnyRole([
            config('filament-shield.super_admin.name', 'super_admin'),
            'DF Admin',
            'DF Geologo',
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(function (): Builder {
                $user = Auth::user();

                if (! $user) {
                    return ShiftReport::query()->whereRaw('1 = 0');
                }

                return app(DrillFlowMetricsService::class)
                    ->scopedShiftReportsQuery($user, [
                        'sede_id' => $this->pageFilters['sede_id'] ?? null,
                        'proyecto_id' => $this->pageFilters['proyecto_id'] ?? null,
                        'contractor_id' => $this->pageFilters['contractor_id'] ?? null,
                        'date_from' => $this->pageFilters['date_from'] ?? null,
                        'date_to' => $this->pageFilters['date_to'] ?? null,
                        'only_approved' => false,
                    ])
                    ->where('status', ShiftReport::STATUS_SUBMITTED)
                    ->with(['contractor', 'machine', 'proyecto', 'drillingRuns.drillHole'])
                    ->orderByDesc('report_date')
                    ->orderByDesc('id');
            })
            ->columns([
                TextColumn::make('report_date')
                    ->label('Fecha')
                    ->date('d/m/Y'),

                TextColumn::make('shift')
                    ->label('Turno')
                    ->badge()
                    ->color(fn (?string $state): string => $state === ShiftReport::SHIFT_DIA ? 'warning' : 'info'),

                TextColumn::make('contractor.name')
                    ->label('Contratista')
                    ->badge()
                    ->color('gray'),

                TextColumn::make('machine.identifier')
                    ->label('Máquina')
                    ->badge()
                    ->color('primary'),

                TextColumn::make('proyecto.nombre')
                    ->label('Proyecto')
                    ->placeholder('—'),

                TextColumn::make('drill_holes')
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

                TextColumn::make('flowmeter_total_m3')
                    ->label('Agua')
                    ->numeric(decimalPlaces: 3)
                    ->suffix(' m³'),

                TextColumn::make('diesel_liters')
                    ->label('Diésel')
                    ->numeric(decimalPlaces: 1)
                    ->suffix(' L'),
            ])
            ->recordUrl(null)
            ->recordAction('review')
            ->actions([
                Action::make('review')
                    ->label('Ver')
                    ->icon('heroicon-m-eye')
                    ->color('primary')
                    ->modalHeading(fn (ShiftReport $record): string => sprintf(
                        'Revisar Reporte — %s · %s · Máq. %s',
                        $record->report_date?->format('d/m/Y') ?? '—',
                        ShiftReport::SHIFT_LABELS[$record->shift] ?? $record->shift,
                        $record->machine?->identifier ?? '—',
                    ))
                    ->modalWidth('5xl')
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Cerrar')
                    ->schema(fn (): array => ShiftReportInfolist::components()),

                Action::make('quickApprove')
                    ->label('Validar')
                    ->icon('heroicon-m-check-badge')
                    ->color('success')
                    ->form([
                        Textarea::make('validation_notes')
                            ->label('Comentarios (Opcional)')
                            ->rows(2)
                            ->nullable(),
                    ])
                    ->action(function (ShiftReport $record, array $data): void {
                        app(ShiftReportValidationService::class)->approve(
                            $record,
                            auth()->user(),
                            $data['validation_notes'] ?? null,
                        );

                        Notification::make()
                            ->title('Reporte validado')
                            ->success()
                            ->send();
                    }),

                Action::make('quickReject')
                    ->label('Rechazar')
                    ->icon('heroicon-m-x-circle')
                    ->color('danger')
                    ->form([
                        Textarea::make('validation_notes')
                            ->label('Motivo del rechazo')
                            ->required()
                            ->rows(3),
                    ])
                    ->action(function (ShiftReport $record, array $data): void {
                        app(ShiftReportValidationService::class)->reject(
                            $record,
                            auth()->user(),
                            (string) $data['validation_notes'],
                        );

                        Notification::make()
                            ->title('Reporte rechazado')
                            ->warning()
                            ->send();
                    }),
            ])
            ->emptyStateHeading('No hay reportes pendientes de validación')
            ->emptyStateDescription('Todos los reportes enviados dentro de los filtros seleccionados ya han sido procesados.');
    }
}

<?php

namespace App\Filament\Resources\SummarySamplesResource\Tables;

use App\Models\DrillHole;
use App\Models\DrillHoleSample;
use App\Models\Proyecto;
use App\Models\WorkOrder;
use Carbon\Carbon;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Notifications\Notification;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SummarySamplesTable
{
    /**
     * Aplica subconsultas, conteos agregados y eager loading ligero para evitar N+1
     * tanto en la tabla principal como en el widget de KPIs.
     */
    public static function applyOptimizedSummarySelects(Builder $query): Builder
    {
        return $query
            ->select('work_orders.*')
            ->addSelect([
                'first_sent_date' => DrillHoleSample::select('sent_date')
                    ->whereColumn('drill_hole_samples.work_order_id', 'work_orders.id')
                    ->whereNotNull('sent_date')
                    ->limit(1),
            ])
            ->withExists([
                'drillHoleSamples as has_archived_samples' => fn (Builder $q) => $q->where('is_archived', true),
            ])
            ->withCount([
                'drillHoleSamples as original_samples_count' => function (Builder $q): void {
                    $q->where(function (Builder $sub): void {
                        $sub->whereNull('sample_type')
                            ->orWhere('sample_type', 'O')
                            ->orWhere('sample_type', '!=', 'CONTROL');
                    });
                },
                'drillHoleSamples as qc_samples_count' => function (Builder $q): void {
                    $q->where('sample_type', 'CONTROL');
                },
                'drillHoleSamples as pulp_samples_count' => function (Builder $q): void {
                    $q->where('sample_type', 'CONTROL')
                        ->where(function (Builder $sub): void {
                            $sub->where('control_type', 'like', '%BLANK%')
                                ->orWhere('control_type', 'like', '%BLK%')
                                ->orWhere('control_type', 'like', '%PULP%')
                                ->orWhere('sample_number', 'like', '%BLK%')
                                ->orWhere('sample_number', 'like', '%BLANK%');
                        });
                },
            ])
            ->with([
                'drillHoleSamples:id,work_order_id,barreno_id,proyecto_id',
                'drillHoleSamples.barreno:id,nombre_barreno',
                'drillHoleSamples.proyecto:id,nombre',
            ]);
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->deferLoading()
            ->striped()
            ->paginationPageOptions([50, 100, 250, 'all'])
            ->defaultPaginationPageOption('all')
            ->stickyableColumns()
            ->persistFiltersInSession()
            ->persistSearchInSession()
            ->filtersLayout(FiltersLayout::AboveContentCollapsible)
            ->filtersFormColumns(4)
            ->columns([
                // ── Columnas fijas (Sticky) ──────────────────────────────────

                TextColumn::make('work_order_code')
                    ->label('Work Order')
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('warning')
                    ->copyable()
                    ->weight('bold')
                    ->icon('heroicon-m-briefcase')
                    ->sticky(),

                TextColumn::make('barrenos_list')
                    ->label('Barreno')
                    ->badge()
                    ->color('info')
                    ->weight('medium')
                    ->wrap()
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas(
                            'drillHoleSamples.barreno',
                            fn (Builder $q) => $q->where('nombre_barreno', 'like', "%{$search}%")
                        );
                    })
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderBy(
                            DrillHoleSample::select('drill_holes.nombre_barreno')
                                ->join('drill_holes', 'drill_holes.id', '=', 'drill_hole_samples.barreno_id')
                                ->whereColumn('drill_hole_samples.work_order_id', 'work_orders.id')
                                ->limit(1),
                            $direction
                        );
                    })
                    ->sticky(),

                // ── Contexto e inventario ────────────────────────────────────

                TextColumn::make('proyectos_list')
                    ->label('Project')
                    ->badge()
                    ->color('gray')
                    ->wrap()
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderBy(
                            DrillHoleSample::select('proyectos.nombre')
                                ->join('proyectos', 'proyectos.id', '=', 'drill_hole_samples.proyecto_id')
                                ->whereColumn('drill_hole_samples.work_order_id', 'work_orders.id')
                                ->limit(1),
                            $direction
                        );
                    })
                    ->stickyable()
                    ->toggleable(),

                TextColumn::make('samples_quantity')
                    ->label('Total Muestras')
                    ->numeric()
                    ->sortable()
                    ->alignCenter()
                    ->summarize(Sum::make()->label('Total')),

                TextColumn::make('logistics_status')
                    ->label('Estatus Logístico')
                    ->state(function (WorkOrder $record): string {
                        if (! empty($record->reception_date)) {
                            return 'Recibida';
                        }

                        $hasArchived = array_key_exists('has_archived_samples', $record->getAttributes())
                            ? (bool) $record->getAttribute('has_archived_samples')
                            : $record->drillHoleSamples()->where('is_archived', true)->exists();

                        if (! empty($record->dispatch_date) || $hasArchived) {
                            return 'Enviada';
                        }

                        return 'Pendiente';
                    })
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'Recibida'  => 'success',
                        'Enviada'   => 'info',
                        'Pendiente' => 'warning',
                        default     => 'gray',
                    })
                    ->icon(fn (string $state): string => match ($state) {
                        'Recibida'  => 'heroicon-m-check-circle',
                        'Enviada'   => 'heroicon-m-paper-airplane',
                        'Pendiente' => 'heroicon-m-clock',
                        default     => 'heroicon-m-question-mark-circle',
                    })
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $term = mb_strtolower(trim($search));
                        if (mb_strlen($term) < 3) {
                            return $query->whereRaw('1 = 0');
                        }

                        $matchesRecibida = str_contains('recibida', $term);
                        $matchesEnviada = str_contains('enviada', $term);
                        $matchesPendiente = str_contains('pendiente', $term);

                        if (! $matchesRecibida && ! $matchesEnviada && ! $matchesPendiente) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->where(function (Builder $q) use ($matchesRecibida, $matchesEnviada, $matchesPendiente): void {
                            if ($matchesRecibida) {
                                $q->orWhereNotNull('work_orders.reception_date');
                            }
                            if ($matchesEnviada) {
                                $q->orWhere(function (Builder $env): void {
                                    self::applyLogisticsEnviadaConstraint($env);
                                });
                            }
                            if ($matchesPendiente) {
                                $q->orWhere(function (Builder $pen): void {
                                    self::applyLogisticsPendienteConstraint($pen);
                                });
                            }
                        });
                    })
                    ->sortable(false)
                    ->stickyable(),

                TextColumn::make('dispatch_date')
                    ->label('Fecha de Envío')
                    ->date('d/m/Y')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        $dir = strtolower($direction) === 'desc' ? 'DESC' : 'ASC';

                        return $query->orderByRaw(
                            'COALESCE(work_orders.dispatch_date, (SELECT sent_date FROM drill_hole_samples WHERE drill_hole_samples.work_order_id = work_orders.id AND sent_date IS NOT NULL LIMIT 1)) ' . $dir
                        );
                    })
                    ->placeholder('Pendiente')
                    ->stickyable(),

                // ── Recepción y seguimiento ──────────────────────────────────

                TextInputColumn::make('received_samples_count')
                    ->label('Muestras Recibidas')
                    ->rules(['nullable', 'integer', 'min:0'])
                    ->extraInputAttributes(function (WorkOrder $record): array {
                        if ($record->received_samples_count === null) {
                            return [];
                        }

                        $received = (int) $record->received_samples_count;
                        $expected = (int) $record->samples_quantity;

                        if ($received < $expected) {
                            return ['class' => 'bg-danger-50 dark:bg-danger-950/60 border-danger-500 dark:border-danger-400 text-danger-700 dark:text-danger-300 font-bold'];
                        }

                        if ($received > $expected) {
                            return ['class' => 'bg-warning-50 dark:bg-warning-950/60 border-warning-500 dark:border-warning-400 text-warning-700 dark:text-warning-300 font-bold'];
                        }

                        return [];
                    })
                    ->afterStateUpdated(function (WorkOrder $record, mixed $state): void {
                        self::recordSummaryActivity($record, 'Muestras recibidas actualizadas', [
                            'received_samples_count' => $state,
                            'samples_quantity'       => $record->samples_quantity,
                        ]);

                        Notification::make()
                            ->title('Muestras recibidas guardadas')
                            ->body("WO {$record->work_order_code} actualizada.")
                            ->success()
                            ->send();
                    })
                    ->sortable()
                    ->summarize(Sum::make()->label('Total')),

                TextColumn::make('reception_discrepancy')
                    ->label('Alerta Recibidas')
                    ->state(function (WorkOrder $record): ?string {
                        if ($record->received_samples_count !== null && (int) $record->received_samples_count < (int) $record->samples_quantity) {
                            $diff = (int) $record->samples_quantity - (int) $record->received_samples_count;
                            return "Faltan {$diff}";
                        }
                        if ($record->received_samples_count !== null && (int) $record->received_samples_count > (int) $record->samples_quantity) {
                            $diff = (int) $record->received_samples_count - (int) $record->samples_quantity;
                            return "+{$diff} extra";
                        }

                        return null;
                    })
                    ->badge()
                    ->color(fn (?string $state): string => str_starts_with($state ?? '', 'Faltan') ? 'danger' : 'warning')
                    ->icon(fn (?string $state): ?string => $state ? 'heroicon-m-exclamation-triangle' : null)
                    ->placeholder('—')
                    ->alignCenter()
                    ->toggleable(),

                TextInputColumn::make('reception_date')
                    ->label('Fecha Recepción')
                    ->type('date')
                    ->rules(['nullable', 'date'])
                    ->extraInputAttributes(['onclick' => 'try { this.showPicker(); } catch (e) {}', 'class' => 'cursor-pointer'])
                    ->getStateUsing(fn (WorkOrder $record): ?string => $record->reception_date?->format('Y-m-d'))
                    ->afterStateUpdated(function (WorkOrder $record, mixed $state): void {
                        self::recordSummaryActivity($record, 'Fecha de recepción actualizada', [
                            'reception_date' => $state,
                        ]);

                        Notification::make()
                            ->title('Fecha de recepción guardada')
                            ->body("WO {$record->work_order_code} actualizada.")
                            ->success()
                            ->send();
                    })
                    ->sortable()
                    ->stickyable(),

                SelectColumn::make('status')
                    ->label('Status WO')
                    ->options(WorkOrder::SUMMARY_STATUSES)
                    ->placeholder('Seleccionar...')
                    ->searchable()
                    ->sortable()
                    ->afterStateUpdated(function (WorkOrder $record, mixed $state): void {
                        self::recordSummaryActivity($record, 'Estatus de WO actualizado', [
                            'status' => $state,
                        ]);

                        Notification::make()
                            ->title('Status WO actualizado')
                            ->body("WO {$record->work_order_code}: " . ($state ?: 'Sin estatus'))
                            ->success()
                            ->send();
                    })
                    ->stickyable(),

                TextColumn::make('turnaround_time')
                    ->label('Turnaround Time')
                    ->state(fn (WorkOrder $record): string => $record->turnaround_time !== null ? "{$record->turnaround_time} días" : 'N/D')
                    ->badge()
                    ->color(fn (WorkOrder $record): string => match (true) {
                        $record->turnaround_time === null => 'gray',
                        $record->turnaround_time <= 7    => 'success',
                        $record->turnaround_time <= 15   => 'warning',
                        default                          => 'danger',
                    })
                    ->tooltip(function (WorkOrder $record): string {
                        $dispatch = $record->dispatch_date;
                        if (! $dispatch) {
                            return 'Sin fecha de envío registrada';
                        }

                        $dispatchFormatted = Carbon::parse($dispatch)->format('d/m/Y');
                        if ($record->reception_date) {
                            $receptionFormatted = Carbon::parse($record->reception_date)->format('d/m/Y');
                            return "Envío: {$dispatchFormatted} → Recepción: {$receptionFormatted} ({$record->turnaround_time} días)";
                        }

                        return "En tránsito desde {$dispatchFormatted} ({$record->turnaround_time} días)";
                    })
                    ->alignCenter()
                    ->stickyable()
                    ->toggleable(),

                TextInputColumn::make('comments')
                    ->label('Comentarios')
                    ->placeholder('Agregar comentario...')
                    ->afterStateUpdated(function (WorkOrder $record, mixed $state): void {
                        self::recordSummaryActivity($record, 'Comentarios actualizados en Summary Samples', [
                            'comments' => $state,
                        ]);
                    })
                    ->toggleable(),

                // ── Desglose por tipo de muestra ─────────────────────────────

                TextColumn::make('original_samples_count')
                    ->label('Original Samples')
                    ->badge()
                    ->color('success')
                    ->alignCenter()
                    ->toggleable()
                    ->summarize(Sum::make()->label('Total')),

                TextColumn::make('qc_samples_count')
                    ->label('QC Samples (Standards)')
                    ->badge()
                    ->color('warning')
                    ->alignCenter()
                    ->toggleable()
                    ->summarize(Sum::make()->label('Total')),

                TextColumn::make('pulp_samples_count')
                    ->label('PULP Samples (Blanks)')
                    ->badge()
                    ->color('info')
                    ->alignCenter()
                    ->toggleable()
                    ->summarize(Sum::make()->label('Total')),

                // ── Archivado en Summary Samples ─────────────────────────────

                ToggleColumn::make('is_summary_archived')
                    ->label('Archivada')
                    ->alignCenter()
                    ->onIcon('heroicon-m-archive-box')
                    ->offIcon('heroicon-m-inbox')
                    ->onColor('success')
                    ->offColor('gray')
                    ->disabled(fn (WorkOrder $record): bool => ! $record->is_summary_archived && ! $record->canBeArchivedInSummary())
                    ->tooltip(function (WorkOrder $record): string {
                        if ($record->is_summary_archived) {
                            return 'Desactivar para devolver a la pestaña Activas';
                        }

                        $reasons = $record->getSummaryArchiveBlockReasons();
                        if (empty($reasons)) {
                            return 'WO completa: activar para mover a Archivadas';
                        }

                        return 'No se puede archivar aún: ' . implode(' • ', $reasons);
                    })
                    ->updateStateUsing(function (WorkOrder $record, mixed $state): bool {
                        $archive = (bool) $state;

                        if ($archive && ! $record->canBeArchivedInSummary()) {
                            $reasons = $record->getSummaryArchiveBlockReasons();

                            Notification::make()
                                ->title('La WO no está completa para archivar')
                                ->body(implode('. ', $reasons) . '.')
                                ->warning()
                                ->send();

                            return (bool) $record->is_summary_archived;
                        }

                        $record->update(['is_summary_archived' => $archive]);

                        self::recordSummaryActivity(
                            $record,
                            $archive ? 'WO archivada en Summary Samples' : 'WO desarchivada en Summary Samples',
                            [
                                'is_summary_archived'    => $archive,
                                'status'                 => $record->status,
                                'reception_date'         => $record->reception_date?->format('Y-m-d'),
                                'received_samples_count' => $record->received_samples_count,
                                'samples_quantity'       => $record->samples_quantity,
                            ]
                        );

                        Notification::make()
                            ->title($archive ? 'Work Order archivada' : 'Work Order restaurada')
                            ->body($archive
                                ? "La WO {$record->work_order_code} se movió a la pestaña Archivadas."
                                : "La WO {$record->work_order_code} regresó a la pestaña Activas.")
                            ->success()
                            ->send();

                        return $archive;
                    }),
            ])
            ->filters([
                Filter::make('dispatch_date_range')
                    ->label('Fecha de Envío')
                    ->columnSpan(2)
                    ->columns(2)
                    ->form([
                        DatePicker::make('dispatch_from')
                            ->label('Envío desde')
                            ->native(false)
                            ->displayFormat('d/m/Y'),
                        DatePicker::make('dispatch_until')
                            ->label('Envío hasta')
                            ->native(false)
                            ->displayFormat('d/m/Y'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $from = $data['dispatch_from'] ?? null;
                        $until = $data['dispatch_until'] ?? null;

                        if (blank($from) && blank($until)) {
                            return $query;
                        }

                        return $query->where(function (Builder $q) use ($from, $until): void {
                            $q->where(function (Builder $direct) use ($from, $until): void {
                                $direct->whereNotNull('work_orders.dispatch_date')
                                    ->when(filled($from), fn (Builder $d) => $d->whereDate('work_orders.dispatch_date', '>=', $from))
                                    ->when(filled($until), fn (Builder $d) => $d->whereDate('work_orders.dispatch_date', '<=', $until));
                            })->orWhere(function (Builder $fallback) use ($from, $until): void {
                                $fallback->whereNull('work_orders.dispatch_date')
                                    ->whereHas('drillHoleSamples', function (Builder $sq) use ($from, $until): void {
                                        $sq->whereNotNull('sent_date')
                                            ->when(filled($from), fn (Builder $s) => $s->whereDate('sent_date', '>=', $from))
                                            ->when(filled($until), fn (Builder $s) => $s->whereDate('sent_date', '<=', $until));
                                    });
                            });
                        });
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];

                        if (filled($data['dispatch_from'] ?? null)) {
                            $indicators['dispatch_from'] = 'Envío desde: ' . Carbon::parse($data['dispatch_from'])->format('d/m/Y');
                        }
                        if (filled($data['dispatch_until'] ?? null)) {
                            $indicators['dispatch_until'] = 'Envío hasta: ' . Carbon::parse($data['dispatch_until'])->format('d/m/Y');
                        }

                        return $indicators;
                    }),

                SelectFilter::make('work_order_id')
                    ->label('Work Order')
                    ->placeholder('Todas las WOs')
                    ->searchable()
                    ->options(
                        fn (): array => WorkOrder::query()
                            ->withSamples()
                            ->orderByDesc('created_at')
                            ->pluck('work_order_code', 'id')
                            ->all()
                    )
                    ->query(
                        fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                            ? $query->where('work_orders.id', $data['value'])
                            : $query
                    ),

                SelectFilter::make('status')
                    ->label('Status WO')
                    ->placeholder('Todos los estatus')
                    ->options(['__pending__' => 'Sin estatus asignado', ...WorkOrder::SUMMARY_STATUSES])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if (blank($value)) {
                            return $query;
                        }

                        if ($value === '__pending__') {
                            return $query->whereNull('work_orders.status');
                        }

                        return $query->where('work_orders.status', $value);
                    }),

                SelectFilter::make('barreno_id')
                    ->label('Barreno')
                    ->placeholder('Todos los barrenos')
                    ->searchable()
                    ->options(
                        fn (): array => DrillHole::query()
                            ->whereHas('drillHoleSamples', fn (Builder $q) => $q->whereNotNull('work_order_id'))
                            ->orderBy('nombre_barreno')
                            ->pluck('nombre_barreno', 'id')
                            ->all()
                    )
                    ->query(
                        fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                            ? $query->whereHas('drillHoleSamples', fn (Builder $q) => $q->where('barreno_id', $data['value']))
                            : $query
                    ),

                SelectFilter::make('proyecto_id')
                    ->label('Proyecto')
                    ->placeholder('Todos los proyectos')
                    ->searchable()
                    ->options(
                        fn (): array => Proyecto::query()
                            ->whereHas('drillHoleSamples', fn (Builder $q) => $q->whereNotNull('work_order_id'))
                            ->orderBy('nombre')
                            ->pluck('nombre', 'id')
                            ->all()
                    )
                    ->query(
                        fn (Builder $query, array $data): Builder => filled($data['value'] ?? null)
                            ? $query->whereHas('drillHoleSamples', fn (Builder $q) => $q->where('proyecto_id', $data['value']))
                            : $query
                    ),

                SelectFilter::make('logistics_status')
                    ->label('Estatus Logístico')
                    ->placeholder('Todos')
                    ->options([
                        'Recibida'  => 'Recibida',
                        'Enviada'   => 'Enviada',
                        'Pendiente' => 'Pendiente',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'Recibida'  => $query->whereNotNull('work_orders.reception_date'),
                            'Enviada'   => self::applyLogisticsEnviadaConstraint($query),
                            'Pendiente' => self::applyLogisticsPendienteConstraint($query),
                            default     => $query,
                        };
                    }),

                Filter::make('has_discrepancy')
                    ->label('Solo con discrepancia en muestras')
                    ->query(
                        fn (Builder $query): Builder => $query
                            ->whereNotNull('work_orders.received_samples_count')
                            ->whereColumn('work_orders.received_samples_count', '!=', 'work_orders.samples_quantity')
                    ),
            ])
            ->recordActions([
                EditAction::make()
                    ->label('Editar Recepción')
                    ->icon('heroicon-o-pencil-square')
                    ->slideOver()
                    ->modalWidth(Width::TwoExtraLarge)
                    ->after(function (WorkOrder $record): void {
                        self::recordSummaryActivity($record, 'Recepción de WO editada desde modal', [
                            'dispatch_date'          => $record->getRawOriginal('dispatch_date'),
                            'reception_date'         => $record->reception_date?->format('Y-m-d'),
                            'received_samples_count' => $record->received_samples_count,
                            'status'                 => $record->status,
                            'comments'               => $record->comments,
                        ]);
                    }),
            ]);
    }

    private static function applyLogisticsEnviadaConstraint(Builder $query): Builder
    {
        return $query
            ->whereNull('work_orders.reception_date')
            ->where(function (Builder $q): void {
                $q->whereNotNull('work_orders.dispatch_date')
                    ->orWhereHas('drillHoleSamples', fn (Builder $sq) => $sq->whereNotNull('sent_date')->orWhere('is_archived', true));
            });
    }

    private static function applyLogisticsPendienteConstraint(Builder $query): Builder
    {
        return $query
            ->whereNull('work_orders.reception_date')
            ->whereNull('work_orders.dispatch_date')
            ->whereDoesntHave('drillHoleSamples', fn (Builder $sq) => $sq->whereNotNull('sent_date')->orWhere('is_archived', true));
    }

    private static function recordSummaryActivity(WorkOrder $record, string $description, array $properties = []): void
    {
        activity('summary_samples')
            ->performedOn($record)
            ->causedBy(auth()->user())
            ->withProperties(array_merge([
                'work_order_code' => $record->work_order_code,
            ], $properties))
            ->log($description);
    }
}

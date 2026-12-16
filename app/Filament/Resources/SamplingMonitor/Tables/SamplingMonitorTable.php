<?php

namespace App\Filament\Resources\SamplingMonitor\Tables;

use App\Filament\Actions\ExportFormatsAction;
use App\Filament\Actions\PreviewSacksAction;
use App\Models\DrillHole;
use App\Models\DrillHoleSample;
use App\Models\SampleSetting;
use App\Models\User;
use App\Models\WorkOrder;
use App\Notifications\WorkOrderDispatchedNotification;
use App\Services\AlsFormFillService;
use App\Services\GapCalculatorService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\BadgeColumn;
use Filament\Tables\Columns\SelectColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification as FacadesNotification;
use Illuminate\Support\HtmlString;

class SamplingMonitorTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->query(
                // Query base sobre WorkOrders que tienen muestras asignadas
                WorkOrder::query()
                    ->select('work_orders.*')
                    ->addSelect([
                        'first_core_size' => DrillHoleSample::select('core_size')
                            ->whereColumn('work_order_id', 'work_orders.id')
                            ->whereNotNull('core_size')
                            ->limit(1),
                    ])
                    ->with(['firstSample.barreno.proyecto', 'firstSample.proyecto'])
                    ->withMin('drillHoleSamples', 'from_depth')
                    ->withMax('drillHoleSamples', 'to_depth')
                    ->withSum('drillHoleSamples', 'weight')
                    ->withMin('drillHoleSamples', 'sample_number')
                    ->withMax('drillHoleSamples', 'sample_number')
                    ->withCount([
                        'drillHoleSamples',
                        'drillHoleSamples as qc_required_count' => function ($q) {
                            $q->requiringQcPhotos();
                        },
                        'drillHoleSamples as qc_completed_count' => function ($q) {
                            $q->requiringQcPhotos()->has('qcPhotos', '>=', DrillHoleSample::QC_PHOTOS_REQUIRED);
                        },
                    ])
                    ->whereHas('drillHoleSamples')
            )
            ->defaultSort('created_at', 'desc')
            ->deferLoading()
            ->paginationPageOptions([50, 100, 250, 'all'])
            ->defaultPaginationPageOption('all')
            ->columns([
                // ── Datos de identificación ──────────────────────────────────

                TextColumn::make('work_order_code')
                    ->label('Work Order')
                    ->searchable()
                    ->sortable()
                    ->badge()
                    ->color('warning')
                    ->copyable()
                    ->weight('bold')
                    ->sticky(),

                TextColumn::make('barreno_nombre')
                    ->label('Barreno')
                    ->getStateUsing(function (WorkOrder $record): string {
                        $sample = $record->relationLoaded('firstSample')
                            ? $record->firstSample
                            : $record->drillHoleSamples()->with('barreno')->first();

                        return $sample?->barreno?->nombre_barreno ?? '—';
                    })
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas(
                            'drillHoleSamples.barreno',
                            fn ($q) => $q->where('nombre_barreno', 'like', "%{$search}%")
                        );
                    })
                    ->badge()
                    ->color('info')
                    ->sticky(),

                TextColumn::make('proyecto_nombre')
                    ->label('Proyecto')
                    ->getStateUsing(function (WorkOrder $record): string {
                        $sample = $record->relationLoaded('firstSample')
                            ? $record->firstSample
                            : $record->drillHoleSamples()->with(['barreno.proyecto', 'proyecto'])->first();

                        $projectName = $sample?->barreno?->proyecto?->nombre
                            ?: $sample?->proyecto?->nombre;

                        return filled($projectName) ? $projectName : 'No capturado';
                    })
                    ->badge(fn (?string $state): bool => $state === 'No capturado')
                    ->color(fn (?string $state): ?string => $state === 'No capturado' ? 'warning' : null)
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas('drillHoleSamples', function (Builder $sampleQuery) use ($search): void {
                            $sampleQuery
                                ->whereHas('barreno.proyecto', fn (Builder $q) => $q->where('nombre', 'like', "%{$search}%"))
                                ->orWhere(function (Builder $fallbackQuery) use ($search): void {
                                    $fallbackQuery
                                        ->where(function (Builder $noBarrenoProjectQuery): void {
                                            $noBarrenoProjectQuery
                                                ->whereNull('barreno_id')
                                                ->orWhereHas('barreno', fn (Builder $bq) => $bq->whereNull('proyecto_id'));
                                        })
                                        ->whereHas('proyecto', fn (Builder $pq) => $pq->where('nombre', 'like', "%{$search}%"));
                                });
                        });
                    })
                    ->sortable(
                        query: fn (Builder $query, string $direction): Builder =>
                        $query->orderBy(
                            DrillHoleSample::query()
                                ->selectRaw('COALESCE(barreno_proyectos.nombre, sample_proyectos.nombre)')
                                ->leftJoin('drill_holes', 'drill_holes.id', '=', 'drill_hole_samples.barreno_id')
                                ->leftJoin('proyectos as barreno_proyectos', 'barreno_proyectos.id', '=', 'drill_holes.proyecto_id')
                                ->leftJoin('proyectos as sample_proyectos', 'sample_proyectos.id', '=', 'drill_hole_samples.proyecto_id')
                                ->whereColumn('drill_hole_samples.work_order_id', 'work_orders.id')
                                ->orderBy('drill_hole_samples.id')
                                ->limit(1),
                            $direction
                        )
                    )
                    ->icon(fn (?string $state): string => $state === 'No capturado' ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-map')
                    ->weight('medium'),

                // ── Métricas agregadas ──────────────────────────────────────

                TextColumn::make('drill_hole_samples_count')
                    ->label('# Muestras')
                    ->numeric()
                    ->sortable()
                    ->badge()
                    ->color('success')
                    ->icon('heroicon-o-beaker'),

                TextColumn::make('drill_hole_samples_sum_weight')
                    ->label('Peso Total (kg)')
                    ->numeric(3)
                    ->sortable()
                    ->suffix(' kg')
                    ->color('gray'),

                // ── Rangos geológicos ────────────────────────────────────────

                TextColumn::make('drill_hole_samples_min_from_depth')
                    ->label('Prof. Inicial (m)')
                    ->numeric(2)
                    ->sortable()
                    ->suffix(' m')
                    ->color('gray'),

                TextColumn::make('drill_hole_samples_max_to_depth')
                    ->label('Prof. Final (m)')
                    ->numeric(2)
                    ->sortable()
                    ->suffix(' m')
                    ->color('gray'),

                // ── Rango de etiquetas ───────────────────────────────────────

                TextColumn::make('drill_hole_samples_min_sample_number')
                    ->label('Muestra Inicio')
                    ->searchable(
                        query: fn(Builder $query, string $search): Builder =>
                        $query->whereHas(
                            'drillHoleSamples',
                            fn($sq) =>
                            $sq->where('sample_number', 'like', "%{$search}%")
                        )
                    )
                    ->badge()
                    ->color('gray'),

                TextColumn::make('drill_hole_samples_max_sample_number')
                    ->label('Muestra Fin')
                    ->badge()
                    ->color('gray'),

                // ── Material ─────────────────────────────────────────────────

                TextColumn::make('core_size_display')
                    ->label('Material')
                    ->getStateUsing(
                        fn(WorkOrder $record): string =>
                        array_key_exists('first_core_size', $record->getAttributes())
                            ? ($record->getAttribute('first_core_size') ?? '—')
                            : ($record->drillHoleSamples()->whereNotNull('core_size')->value('core_size') ?? '—')
                    )
                    ->badge()
                    ->color(fn (string $state): string => DrillHoleSample::coreSizeBadgeColor($state)),

                TextColumn::make('qc_photos_summary')
                    ->label('Fotos QC')
                    ->getStateUsing(function (WorkOrder $record): string {
                        $req = $record->qc_required_count ?? $record->drillHoleSamples()->requiringQcPhotos()->count();
                        if ($req === 0) {
                            return 'Sin QC';
                        }
                        $comp = $record->qc_completed_count ?? $record->drillHoleSamples()->requiringQcPhotos()->has('qcPhotos', '>=', DrillHoleSample::QC_PHOTOS_REQUIRED)->count();
                        return "{$comp}/{$req}";
                    })
                    ->badge()
                    ->color(function (WorkOrder $record): string {
                        $req = $record->qc_required_count ?? $record->drillHoleSamples()->requiringQcPhotos()->count();
                        if ($req === 0) {
                            return 'gray';
                        }
                        $comp = $record->qc_completed_count ?? $record->drillHoleSamples()->requiringQcPhotos()->has('qcPhotos', '>=', DrillHoleSample::QC_PHOTOS_REQUIRED)->count();
                        return $comp >= $req ? 'success' : 'danger';
                    })
                    ->icon(function (WorkOrder $record): ?string {
                        $req = $record->qc_required_count ?? $record->drillHoleSamples()->requiringQcPhotos()->count();
                        if ($req === 0) return null;
                        $comp = $record->qc_completed_count ?? $record->drillHoleSamples()->requiringQcPhotos()->has('qcPhotos', '>=', DrillHoleSample::QC_PHOTOS_REQUIRED)->count();
                        return $comp >= $req ? 'heroicon-m-check-circle' : 'heroicon-m-camera';
                    })
                    ->tooltip(function (WorkOrder $record): string {
                        $req = $record->qc_required_count ?? $record->drillHoleSamples()->requiringQcPhotos()->count();
                        if ($req === 0) {
                            return 'Esta orden no contiene muestras de control (estándares o blancos)';
                        }
                        $comp = $record->qc_completed_count ?? $record->drillHoleSamples()->requiringQcPhotos()->has('qcPhotos', '>=', DrillHoleSample::QC_PHOTOS_REQUIRED)->count();
                        return $comp >= $req ? 'Todas las muestras QC tienen sus 2 fotos obligatorias' : 'Faltan fotos QC por documentar en esta orden. Clic para ir al módulo.';
                    })
                    ->url(function (WorkOrder $record): ?string {
                        $req = $record->qc_required_count ?? $record->drillHoleSamples()->requiringQcPhotos()->count();
                        if ($req === 0) return null;
                        return \App\Filament\Pages\QcPhotoEvidence::getUrl(['workOrderId' => $record->id, 'filter' => 'pending']);
                    })
                    ->openUrlInNewTab(false)
                    ->sortable(false),

                // ── Campos logísticos editables inline ───────────────────────
                // Nota: estos campos viven en drill_hole_samples pero se editan
                // a nivel de WorkOrder (actualizan todas las muestras de la WO).
                // Para lograrlo, usamos columnas que leen el valor del primer
                // registro y guardan en todos via observer/evento en el modelo.
                // El modelo de la tabla es WorkOrder, así que usamos
                // un campo virtual sincronizado:

                SelectColumn::make('coreshack')
                    ->label('Coreshack')
                    ->options([
                        'San Miguel'   => 'San Miguel',
                        'Nuevo Balsas' => 'Nuevo Balsas',
                    ])
                    ->placeholder('Seleccionar...')
                    ->getStateUsing(
                        fn(WorkOrder $record): ?string =>
                        $record->coreshack ?? self::resolveFirstSampleValue($record, 'coreshack')
                    )
                    ->updateStateUsing(function (WorkOrder $record, ?string $state): void {
                        $record->update(['coreshack' => $state]);
                        DrillHoleSample::where('work_order_id', $record->id)
                            ->update(['coreshack' => $state]);
                    })
                    ->sortable(),

                SelectColumn::make('hole_status_display')
                    ->label('Estado del Barreno')
                    ->options([
                        'Ongoing Sampling' => 'Ongoing Sampling',
                        'End of Hole' => 'End of Hole',
                    ])
                    ->getStateUsing(
                        fn(WorkOrder $record): ?string =>
                        self::resolveFirstSampleValue($record, 'hole_status')
                    )
                    ->updateStateUsing(function (WorkOrder $record, ?string $state): void {
                        DrillHoleSample::where('work_order_id', $record->id)
                            ->update(['hole_status' => $state]);
                    })
                    ->sortable(
                        query: fn(Builder $query, string $direction): Builder =>
                        $query->orderBy(
                            DrillHoleSample::select('hole_status')
                                ->whereColumn('work_order_id', 'work_orders.id')
                                ->limit(1),
                            $direction
                        )
                    ),

                TextColumn::make('sent_date_display')
                    ->label('Fecha de Envío')
                    ->getStateUsing(function (WorkOrder $record): ?string {
                        $sentDate = self::resolveFirstSampleValue($record, 'sent_date');

                        return $sentDate ? Carbon::parse($sentDate)->format('d/m/Y') : '—';
                    })
                    ->placeholder('—'),

                SelectColumn::make('bags_sacks_status_display')
                    ->label('Estado Bolsas/Sacos')
                    ->options([
                        'Printed' => 'Impreso',
                        'In Process' => 'En Proceso',
                        'Completed' => 'Completado',
                    ])
                    ->getStateUsing(
                        fn(WorkOrder $record): ?string =>
                        self::resolveFirstSampleValue($record, 'bags_sacks_status')
                    )
                    ->updateStateUsing(function (WorkOrder $record, ?string $state): void {
                        DrillHoleSample::where('work_order_id', $record->id)
                            ->update(['bags_sacks_status' => $state]);
                    }),

                SelectColumn::make('responsible_supervisor_display')
                    ->label('Supervisor')
                    ->options([
                        'MF' => 'MF',
                        'EC' => 'EC',
                    ])
                    ->getStateUsing(
                        fn(WorkOrder $record): ?string =>
                        self::resolveFirstSampleValue($record, 'responsible_supervisor')
                    )
                    ->updateStateUsing(function (WorkOrder $record, ?string $state): void {
                        DrillHoleSample::where('work_order_id', $record->id)
                            ->update(['responsible_supervisor' => $state]);
                    }),

                SelectColumn::make('sampling_status_display')
                    ->label('Estado Muestreo')
                    ->options([
                        'Pending' => 'Pendiente',
                        'In Progress' => 'En Progreso',
                        'Completed' => 'Completado',
                    ])
                    ->getStateUsing(
                        fn(WorkOrder $record): ?string =>
                        self::resolveFirstSampleValue($record, 'sampling_status')
                    )
                    ->updateStateUsing(function (WorkOrder $record, ?string $state): void {
                        DrillHoleSample::where('work_order_id', $record->id)
                            ->update(['sampling_status' => $state]);
                    }),

                ToggleColumn::make('rush_display')
                    ->label('RUSH')
                    ->getStateUsing(
                        fn(WorkOrder $record): bool =>
                        (bool) self::resolveFirstSampleValue($record, 'rush')
                    )
                    ->updateStateUsing(function (WorkOrder $record, bool $state): void {
                        DrillHoleSample::where('work_order_id', $record->id)
                            ->update(['rush' => $state]);
                    }),

                TextInputColumn::make('comentarios_display')
                    ->label('Comentarios')
                    ->getStateUsing(
                        fn(WorkOrder $record): ?string =>
                        self::resolveFirstSampleValue($record, 'comentarios')
                    )
                    ->updateStateUsing(function (WorkOrder $record, ?string $state): void {
                        DrillHoleSample::where('work_order_id', $record->id)
                            ->update(['comentarios' => $state]);
                    })
                    ->placeholder('Agregar nota...'),
            ])

            // ── Filtros ───────────────────────────────────────────────────────

            ->filters([
                SelectFilter::make('barreno_id')
                    ->label('Barreno')
                    ->placeholder('Todos los barrenos')
                    ->searchable()
                    ->options(
                        fn(): array => DrillHole::query()
                            ->whereHas('drillHoleSamples', fn(Builder $q) => $q->whereNotNull('work_order_id'))
                            ->orderBy('nombre_barreno')
                            ->pluck('nombre_barreno', 'id')
                            ->all()
                    )
                    ->query(
                        fn(Builder $query, array $data): Builder => filled($data['value'] ?? null)
                            ? $query->whereHas(
                                'drillHoleSamples',
                                fn(Builder $q) => $q->where('barreno_id', $data['value'])
                            )
                            : $query
                    ),

                SelectFilter::make('coreshack')
                    ->label('Coreshack')
                    ->options([
                        'San Miguel'   => 'San Miguel',
                        'Nuevo Balsas' => 'Nuevo Balsas',
                    ])
                    ->query(
                        fn(Builder $query, array $data): Builder =>
                        isset($data['value'])
                        ? $query->where(function ($q) use ($data) {
                            $q->where('coreshack', $data['value'])
                              ->orWhereHas('drillHoleSamples', fn($sq) => $sq->where('coreshack', $data['value']));
                        })
                        : $query
                    ),

                SelectFilter::make('sampling_status')
                    ->label('Estado de Muestreo')
                    ->options([
                        'Pending' => 'Pendiente',
                        'In Progress' => 'En Progreso',
                        'Completed' => 'Completado',
                    ])
                    ->query(
                        fn(Builder $query, array $data): Builder =>
                        isset($data['value'])
                        ? $query->whereHas(
                            'drillHoleSamples',
                            fn($q) =>
                            $q->where('sampling_status', $data['value'])
                        )
                        : $query
                    ),

                SelectFilter::make('hole_status')
                    ->label('Estado del Barreno')
                    ->options([
                        'Ongoing Sampling' => 'Ongoing Sampling',
                        'End of Hole' => 'End of Hole',
                    ])
                    ->query(
                        fn(Builder $query, array $data): Builder =>
                        isset($data['value'])
                        ? $query->whereHas(
                            'drillHoleSamples',
                            fn($q) =>
                            $q->where('hole_status', $data['value'])
                        )
                        : $query
                    ),

                SelectFilter::make('bags_sacks_status')
                    ->label('Estado Bolsas/Sacos')
                    ->options([
                        'Printed' => 'Impreso',
                        'In Process' => 'En Proceso',
                        'Completed' => 'Completado',
                    ])
                    ->query(
                        fn(Builder $query, array $data): Builder =>
                        isset($data['value'])
                        ? $query->whereHas(
                            'drillHoleSamples',
                            fn($q) =>
                            $q->where('bags_sacks_status', $data['value'])
                        )
                        : $query
                    ),

                SelectFilter::make('responsible_supervisor')
                    ->label('Supervisor')
                    ->options([
                        'MF' => 'MF',
                        'EC' => 'EC',
                    ])
                    ->query(
                        fn(Builder $query, array $data): Builder =>
                        isset($data['value'])
                        ? $query->whereHas(
                            'drillHoleSamples',
                            fn($q) =>
                            $q->where('responsible_supervisor', $data['value'])
                        )
                        : $query
                    ),

                SelectFilter::make('qc_photos_status')
                    ->label('Estado Fotos QC')
                    ->options([
                        'completed' => 'Fotos QC Completas (✓)',
                        'pending'   => 'Fotos QC Incompletas / Pendientes (⚠)',
                        'no_qc'     => 'Sin Muestras QC',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $val = $data['value'] ?? null;
                        if (!$val) return $query;

                        if ($val === 'pending') {
                            return $query->whereHas('drillHoleSamples', function ($q) {
                                $q->requiringQcPhotos()->missingQcPhotos();
                            });
                        } elseif ($val === 'completed') {
                            return $query->whereHas('drillHoleSamples', function ($q) {
                                $q->requiringQcPhotos();
                            })->whereDoesntHave('drillHoleSamples', function ($q) {
                                $q->requiringQcPhotos()->missingQcPhotos();
                            });
                        } elseif ($val === 'no_qc') {
                            return $query->whereDoesntHave('drillHoleSamples', function ($q) {
                                $q->requiringQcPhotos();
                            });
                        }
                        return $query;
                    }),
            ])

            // ── Acciones por fila ─────────────────────────────────────────────

            ->recordActions([
                Action::make('edit_logistics')
                    ->label('Editar Logística')
                    ->icon('heroicon-o-pencil-square')
                    ->color('gray')
                    ->slideOver()
                    ->fillForm(function (WorkOrder $record): array {
                        $sample = $record->drillHoleSamples()->first();
                        return [
                            'coreshack' => $record->coreshack ?? $sample?->coreshack,
                            'hole_status' => $sample?->hole_status,
                            'sent_date' => $sample?->sent_date?->format('Y-m-d'),
                            'bags_sacks_status' => $sample?->bags_sacks_status,
                            'responsible_supervisor' => $sample?->responsible_supervisor,
                            'sampling_status' => $sample?->sampling_status ?? 'Pending',
                            'rush' => (bool) ($sample?->rush ?? false),
                            'comentarios' => $sample?->comentarios,
                        ];
                    })
                    ->form([
                        \Filament\Forms\Components\Select::make('coreshack')
                            ->label('Coreshack')
                            ->options([
                                'San Miguel'   => 'San Miguel',
                                'Nuevo Balsas' => 'Nuevo Balsas',
                            ])
                            ->placeholder('Seleccionar...'),
                        \Filament\Forms\Components\Select::make('hole_status')
                            ->label('Estado del Barreno')
                            ->options([
                                'Ongoing Sampling' => 'Ongoing Sampling',
                                'End of Hole' => 'End of Hole',
                            ]),
                        \Filament\Forms\Components\DatePicker::make('sent_date')
                            ->label('Fecha de Envío')
                            ->displayFormat('d/m/Y'),
                        \Filament\Forms\Components\Select::make('bags_sacks_status')
                            ->label('Estado Bolsas/Sacos')
                            ->options([
                                'Printed' => 'Impreso',
                                'In Process' => 'En Proceso',
                                'Completed' => 'Completado',
                            ]),
                        \Filament\Forms\Components\Select::make('responsible_supervisor')
                            ->label('Supervisor Responsable')
                            ->options([
                                'MF' => 'MF',
                                'EC' => 'EC',
                            ]),
                        \Filament\Forms\Components\Select::make('sampling_status')
                            ->label('Estado de Muestreo')
                            ->options([
                                'Pending' => 'Pendiente',
                                'In Progress' => 'En Progreso',
                                'Completed' => 'Completado',
                            ]),
                        \Filament\Forms\Components\Toggle::make('rush')
                            ->label('RUSH')
                            ->inline(false),
                        \Filament\Forms\Components\Textarea::make('comentarios')
                            ->label('Comentarios')
                            ->rows(3),
                    ])
                    ->action(function (WorkOrder $record, array $data): void {
                        DrillHoleSample::where('work_order_id', $record->id)
                            ->update([
                                'coreshack' => $data['coreshack'] ?? null,
                                'hole_status' => $data['hole_status'] ?? null,
                                'sent_date' => $data['sent_date'] ?? null,
                                'bags_sacks_status' => $data['bags_sacks_status'] ?? null,
                                'responsible_supervisor' => $data['responsible_supervisor'] ?? null,
                                'sampling_status' => $data['sampling_status'] ?? 'Pending',
                                'rush' => $data['rush'] ?? false,
                                'comentarios' => $data['comentarios'] ?? null,
                            ]);

                        $record->update([
                            'coreshack' => $data['coreshack'] ?? null,
                            'dispatch_date' => $data['sent_date'] ?? null,
                        ]);

                        Notification::make()
                            ->title('Logística actualizada')
                            ->body("WO {$record->work_order_code} actualizada correctamente.")
                            ->success()
                            ->send();
                    }),

                Action::make('export_als')
                    ->label('Formulario ALS')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('primary')
                    ->hidden()
                    ->requiresConfirmation()
                    ->modalHeading('Generar Formulario ALS')
                    ->modalDescription('Se generará el PDF del formulario ALS Geochemistry con las muestras de esta Work Order.')
                    ->modalSubmitActionLabel('Generar PDF')
                    ->action(function (WorkOrder $record, AlsFormFillService $service) {
                        return $service->generate($record);
                    }),

                Action::make('export_sacks')
                    ->label('Costales')
                    ->icon('heroicon-o-table-cells')
                    ->color('success')
                    ->hidden()
                    ->requiresConfirmation()
                    ->modalHeading('Registro de Costales (Excel)')
                    ->modalDescription('Se generará el reporte Excel de Registro de Costales para el despacho al laboratorio.')
                    ->modalSubmitActionLabel('Descargar Excel')
                    ->action(function (WorkOrder $record, \App\Services\SackFormGeneratorService $service) {
                        try {
                            return $service->generate($record);
                        } catch (\Throwable $e) {
                            Notification::make()
                                ->title('Error al generar Registro de Costales')
                                ->body($e->getMessage())
                                ->danger()
                                ->persistent()
                                ->send();

                            return null;
                        }
                    }),

                PreviewSacksAction::make(),

                ExportFormatsAction::make(),

                Action::make('send_order')
                    ->label(fn (WorkOrder $record): string => (bool) self::resolveFirstSampleValue($record, 'is_archived') ? 'Devolver' : 'Enviar')
                    ->icon(fn (WorkOrder $record): string => (bool) self::resolveFirstSampleValue($record, 'is_archived') ? 'heroicon-o-arrow-uturn-left' : 'heroicon-o-paper-airplane')
                    ->color(fn (WorkOrder $record): string => (bool) self::resolveFirstSampleValue($record, 'is_archived') ? 'gray' : 'success')
                    ->modalHeading(function (WorkOrder $record): string {
                        $isArchived = (bool) $record->drillHoleSamples()->value('is_archived');
                        if ($isArchived) {
                            return "Devolver WO {$record->work_order_code} a Por Enviar";
                        }

                        $missing = self::getMissingSendRequirements($record);
                        if (!empty($missing)) {
                            return "Requisitos Incompletos - WO {$record->work_order_code}";
                        }

                        $sentDate = $record->drillHoleSamples()->whereNotNull('sent_date')->value('sent_date');
                        return empty($sentDate)
                            ? "Enviar Orden - WO {$record->work_order_code}"
                            : "Confirmar Envío - WO {$record->work_order_code}";
                    })
                    ->modalDescription(function (WorkOrder $record): ?string {
                        $isArchived = (bool) $record->drillHoleSamples()->value('is_archived');
                        if ($isArchived) {
                            return "¿Deseas regresar esta orden de trabajo a la pestaña 'Por Enviar'?";
                        }

                        $missing = self::getMissingSendRequirements($record);
                        if (!empty($missing)) {
                            return "No es posible enviar la orden al laboratorio porque faltan datos obligatorios en la tabla.";
                        }

                        $sentDate = $record->drillHoleSamples()->whereNotNull('sent_date')->value('sent_date');
                        if (empty($sentDate)) {
                            return "No existe una fecha capturada de envío para esta orden de trabajo. Se sugiere asignar la fecha actual (" . now()->format('d/m/Y') . ") como fecha de envío. Si no es correcto, puedes seleccionar otra fecha o cancelar para asignarla manualmente.";
                        }

                        $dateFormatted = Carbon::parse($sentDate)->format('d/m/Y');
                        $supervisor = $record->drillHoleSamples()->whereNotNull('responsible_supervisor')->value('responsible_supervisor');
                        return "Se marcará la orden {$record->work_order_code} como enviada al laboratorio con fecha de envío {$dateFormatted} y supervisor {$supervisor}.";
                    })
                    ->modalSubmitAction(function ($action, WorkOrder $record) {
                        $isArchived = (bool) $record->drillHoleSamples()->value('is_archived');
                        if ($isArchived) {
                            return $action;
                        }

                        $missing = self::getMissingSendRequirements($record);
                        return !empty($missing) ? false : $action;
                    })
                    ->modalSubmitActionLabel(function (WorkOrder $record): string {
                        $isArchived = (bool) $record->drillHoleSamples()->value('is_archived');
                        if ($isArchived) {
                            return "Sí, Devolver";
                        }

                        $sentDate = $record->drillHoleSamples()->whereNotNull('sent_date')->value('sent_date');
                        return empty($sentDate) ? "Asignar Fecha y Enviar" : "Confirmar Envío";
                    })
                    ->form(function (WorkOrder $record): array {
                        $isArchived = (bool) $record->drillHoleSamples()->value('is_archived');
                        if ($isArchived) {
                            return [];
                        }

                        $missing = self::getMissingSendRequirements($record);
                        if (!empty($missing)) {
                            $listHtml = '<ul>' . implode('', array_map(fn ($m) => "<li>• {$m}</li>", $missing)) . '</ul>';

                            $qcPendingCount = $record->drillHoleSamples()->requiringQcPhotos()->missingQcPhotos()->count();
                            $qcLinkHtml = '';
                            if ($qcPendingCount > 0) {
                                $url = \App\Filament\Pages\QcPhotoEvidence::getUrl(['workOrderId' => $record->id, 'filter' => 'pending']);
                                $qcLinkHtml = '<div style="margin-top: 12px;"><a href="' . $url . '" style="display: inline-flex; align-items: center; gap: 6px; padding: 7px 14px; background-color: #dc2626; color: white; border-radius: 6px; text-decoration: none; font-size: 12px; font-weight: bold; box-shadow: 0 1px 2px rgba(0,0,0,0.1);">📷 Ir a capturar fotos QC de esta orden (' . $qcPendingCount . ' pendientes)</a></div>';
                            }

                            return [
                                Placeholder::make('missing_warning')
                                    ->label('Requisitos Pendientes para Envío')
                                    ->content(new HtmlString('<div style="padding: 14px 16px; background-color: #fef2f2; color: #991b1b; border: 1px solid #fecaca; border-radius: 8px; font-size: 13px; line-height: 1.5;"><strong>Atención:</strong> Para poder enviar esta orden al laboratorio, primero debes solventar los siguientes requerimientos:<div style="margin-top: 8px; font-weight: 600;">' . $listHtml . '</div>' . $qcLinkHtml . '<p style="margin-top: 10px; font-size: 12px; color: #b91c1c;">Por favor solventa los requerimientos indicados antes de intentar liberar el envío.</p></div>')),
                            ];
                        }

                        $sentDate = $record->drillHoleSamples()->whereNotNull('sent_date')->value('sent_date');
                        if (!empty($sentDate)) {
                            return [];
                        }

                        return [
                            DatePicker::make('sent_date')
                                ->label('Fecha de Envío')
                                ->default(now()->format('Y-m-d'))
                                ->required()
                                ->native(false)
                                ->helperText('Por defecto se asigna la fecha de hoy. Puedes cambiarla o cancelar si deseas capturarla después.'),
                        ];
                    })
                    ->action(function (WorkOrder $record, array $data, Action $action): void {
                        $isArchived = (bool) $record->drillHoleSamples()->value('is_archived');

                        if ($isArchived) {
                            DrillHoleSample::where('work_order_id', $record->id)
                                ->update(['is_archived' => false, 'sent_date' => null]);

                            $record->update(['sent_to_lab' => false, 'dispatch_date' => null]);

                            Notification::make()
                                ->title('Orden devuelta a Por Enviar')
                                ->body("La WO {$record->work_order_code} fue devuelta a la lista 'Por Enviar'.")
                                ->info()
                                ->send();
                            return;
                        }

                        $missing = self::getMissingSendRequirements($record);
                        if (!empty($missing)) {
                            Notification::make()
                                ->title('Requisitos incompletos')
                                ->body('Faltan campos obligatorios para enviar la orden: ' . implode(', ', $missing))
                                ->danger()
                                ->send();
                            return;
                        }

                        $sentDate = $data['sent_date'] ?? ($action->getArguments()['sent_date'] ?? null);
                        if (!empty($sentDate)) {
                            DrillHoleSample::where('work_order_id', $record->id)
                                ->update(['sent_date' => $sentDate]);

                            $record->update(['dispatch_date' => $sentDate]);
                        }

                        DrillHoleSample::where('work_order_id', $record->id)
                            ->update(['is_archived' => true]);

                        // Marcar la WO como enviada (fuente de verdad para restricciones de edición)
                        $record->update(['sent_to_lab' => true]);

                        // Enviar notificaciones de campana
                        $samplesCount = $record->drillHoleSamples()->count();
                        $dispatcherName = auth()->user()?->name ?? 'Supervisor';

                        // 1. A los geólogos asociados a las muestras de esta WO (informativo sin botón al monitor)
                        $geologistIds = $record->drillHoleSamples()->whereNotNull('user_id')->pluck('user_id')->unique();
                        if ($geologistIds->isNotEmpty()) {
                            $geologistUsers = User::whereIn('id', $geologistIds)->get();
                            if ($geologistUsers->isNotEmpty()) {
                                FacadesNotification::send(
                                    $geologistUsers,
                                    new WorkOrderDispatchedNotification($record->work_order_code, $samplesCount, $dispatcherName, false)
                                );
                            }
                        }

                        // 2. A la Administradora Core Shack y Super Admin (con botón al Monitor)
                        $adminUsers = User::where(function ($q) {
                            $q->whereHas('roles', function ($rq) {
                                $rq->whereIn('name', ['super_admin', 'Admin CoreFlow', 'Administrador', 'Admin']);
                            })->orWhere('id', 1);
                        })->get()->unique('id');

                        if ($adminUsers->isNotEmpty()) {
                            FacadesNotification::send(
                                $adminUsers,
                                new WorkOrderDispatchedNotification($record->work_order_code, $samplesCount, $dispatcherName, true)
                            );
                        }

                        // Refrescar campana en vivo para el usuario actual si es admin
                        $action->getLivewire()?->dispatch('databaseNotificationsSent');

                        Notification::make()
                            ->title('Orden Enviada al Laboratorio')
                            ->body("La WO {$record->work_order_code} se ha marcado como enviada y se movió a la pestaña 'Enviados'.")
                            ->success()
                            ->send();
                    }),
            ])

            ->toolbarActions([
                \Filament\Actions\BulkActionGroup::make([]),
            ]);
    }

    /**
     * Lee un atributo de la primera muestra ya precargada en memoria,
     * con fallback a consulta directa si la relación no fue eager-loaded.
     */
    private static function resolveFirstSampleValue(WorkOrder $record, string $attribute): mixed
    {
        if ($record->relationLoaded('firstSample')) {
            return $record->firstSample?->{$attribute};
        }

        return $record->drillHoleSamples()->value($attribute);
    }

    /**
     * Revisa si faltan requisitos obligatorios para enviar la orden:
     * - Supervisor Responsable y Estado de Muestreo.
     * - GAPs sin validar en los barrenos de la orden.
     * - Errores de captura sin corregir (traslapes, profundidades inválidas, errores en BD).
     * - Core Size capturado en las muestras originales.
     */
    public static function getMissingSendRequirements(WorkOrder $record): array
    {
        $missing = [];

        $supervisor = $record->drillHoleSamples()->whereNotNull('responsible_supervisor')->value('responsible_supervisor');
        if (empty($supervisor)) {
            $missing[] = 'Supervisor Responsable';
        }

        $samplingStatus = $record->drillHoleSamples()->whereNotNull('sampling_status')->value('sampling_status');
        if (empty($samplingStatus)) {
            $missing[] = 'Estado de Muestreo';
        }

        // Cargar muestras con barreno para validaciones técnicas
        $samples = $record->drillHoleSamples()->with('barreno')->get();

        if ($samples->isEmpty()) {
            $missing[] = 'La orden no contiene muestras';
            return $missing;
        }

        // 1. Validar Core Size en muestras originales
        $missingCoreSizeCount = $samples->filter(function ($s) {
            $isControl = strtolower((string) $s->sample_type) === 'control' || !empty($s->control_type);
            if ($isControl) {
                return false;
            }
            $cs = $s->core_size ?: $s->barreno?->core_size;
            return empty($cs);
        })->count();

        if ($missingCoreSizeCount > 0) {
            $missing[] = "Core Size faltante en {$missingCoreSizeCount} muestra(s) original(es)";
        }

        // 2. Validar que no haya errores pendientes en la BD
        $samplesWithErrors = $samples->filter(function ($s) {
            return !empty($s->errors) && is_array($s->errors) && count($s->errors) > 0;
        });

        if ($samplesWithErrors->isNotEmpty()) {
            $errCount = $samplesWithErrors->count();
            $missing[] = "{$errCount} muestra(s) tienen errores de validación sin corregir";
        }

        // 3. Validar GAPs sin validar y traslapes por barreno
        $barrenos = $samples->pluck('barreno')->filter()->unique('id');

        foreach ($barrenos as $barreno) {
            $barrenoSamples = $samples->where('barreno_id', $barreno->id)
                ->filter(fn($s) => strtolower((string)$s->sample_type) !== 'control' && empty($s->control_type));

            $minFrom = $barrenoSamples->whereNotNull('from_depth')->min('from_depth');
            $maxTo   = $barrenoSamples->whereNotNull('to_depth')->max('to_depth');

            // Verificar GAPs no validados en el tramo de la orden
            $gaps = GapCalculatorService::calculateGaps($barreno);
            if (!empty($gaps) && $minFrom !== null && $maxTo !== null) {
                $intersectingGaps = [];
                foreach ($gaps as $g) {
                    if ($g['from_depth'] < $maxTo && $g['to_depth'] > $minFrom) {
                        $intersectingGaps[] = "{$g['from_depth']}m - {$g['to_depth']}m";
                    }
                }

                if (!empty($intersectingGaps)) {
                    $gapsStr = implode(', ', array_slice($intersectingGaps, 0, 3));
                    $missing[] = "GAPs sin validar en barreno {$barreno->nombre_barreno} ({$gapsStr})";
                }
            }

            // Verificar traslapes de profundidad en todo el barreno (incluyendo cruces contra otras WOs)
            $woSampleIds = $barrenoSamples->pluck('id')->flip()->all();

            $allBarrenoOriginals = DrillHoleSample::query()
                ->where('barreno_id', $barreno->id)
                ->where(function ($q) {
                    $q->whereNull('sample_type')
                      ->orWhere('sample_type', 'O')
                      ->orWhereNotIn('sample_type', ['CONTROL', 'Control', 'control']);
                })
                ->where(function ($q) {
                    $q->whereNull('control_type')
                      ->orWhere('control_type', '');
                })
                ->whereNotNull('from_depth')
                ->whereNotNull('to_depth')
                ->with('workOrder:id,work_order_code')
                ->orderBy('from_depth', 'asc')
                ->orderBy('id', 'asc')
                ->get(['id', 'sample_number', 'from_depth', 'to_depth', 'work_order_id']);

            $maxToSample = null;
            foreach ($allBarrenoOriginals as $s) {
                $from = (float) $s->from_depth;
                $to   = (float) $s->to_depth;

                if ($from >= $to) {
                    if (isset($woSampleIds[$s->id])) {
                        $missing[] = "Muestra {$s->sample_number}: Profundidad inválida (FROM {$from}m >= TO {$to}m)";
                        break;
                    }
                    continue;
                }

                if ($maxToSample !== null && $from < ((float) $maxToSample->to_depth - 0.001)) {
                    $sInWo = isset($woSampleIds[$s->id]);
                    $prevInWo = isset($woSampleIds[$maxToSample->id]);

                    if ($sInWo || $prevInWo) {
                        $woSample = $sInWo ? $s : $maxToSample;
                        $otherSample = $sInWo ? $maxToSample : $s;
                        $otherWoSuffix = (!isset($woSampleIds[$otherSample->id]) && $otherSample->workOrder?->work_order_code)
                            ? " (WO {$otherSample->workOrder->work_order_code})"
                            : '';

                        $missing[] = "Traslape en barreno {$barreno->nombre_barreno}: Muestra {$woSample->sample_number} ({$woSample->from_depth}m - {$woSample->to_depth}m) traslapa con muestra {$otherSample->sample_number}{$otherWoSuffix} ({$otherSample->from_depth}m - {$otherSample->to_depth}m)";
                        break;
                    }
                }

                if ($maxToSample === null || $to > (float) $maxToSample->to_depth) {
                    $maxToSample = $s;
                }
            }
        }

        // 4. Validar Fotografías obligatorias de muestras de control (QC)
        $requireQcPhotos = (bool) (SampleSetting::getSettings()->require_qc_photos ?? true);
        if ($requireQcPhotos) {
            $missingQcSamples = $record->drillHoleSamples()
                ->requiringQcPhotos()
                ->missingQcPhotos()
                ->with(['standardSample', 'qcPhotos'])
                ->withCount('qcPhotos')
                ->get();

            if ($missingQcSamples->isNotEmpty()) {
                $missingDetails = $missingQcSamples->map(function ($s) {
                    $c = $s->qc_photos_count ?? $s->qcPhotos()->count();
                    $label = $s->standardSample?->standard_name ?? $s->control_type;
                    return "{$s->sample_number} ({$label}: {$c}/2 fotos)";
                })->implode(', ');

                $count = $missingQcSamples->count();
                $missing[] = "Fotografías QC obligatorias pendientes en {$count} muestra(s): {$missingDetails}. Se requieren 2 fotos por muestra (Báscula y Muestras circundantes).";
            }
        }

        return $missing;
    }
}

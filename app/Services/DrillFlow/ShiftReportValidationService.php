<?php

namespace App\Services\DrillFlow;

use App\Models\DrillFlow\Contractor;
use App\Models\DrillFlow\DfDrillHole;
use App\Models\DrillFlow\ShiftDrillingRun;
use App\Models\DrillFlow\ShiftReport;
use App\Models\User;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

class ShiftReportValidationService
{
    /**
     * Validates duplicate machine/date/shift and hole/date/shift rules.
     *
     * @param  array<int, int|string>  $drillHoleIds
     * @return array<int, string>
     */
    public function validateUniqueness(
        ?int $machineId,
        ?string $reportDate,
        ?string $shift,
        array $drillHoleIds,
        ?int $ignoreReportId = null,
    ): array {
        $errors = [];

        if (! $reportDate || ! $shift) {
            return $errors;
        }

        $shiftNormalized = strtoupper(trim($shift));

        if ($machineId) {
            $duplicateMachine = ShiftReport::query()
                ->where('machine_id', $machineId)
                ->whereDate('report_date', $reportDate)
                ->where('shift', $shiftNormalized)
                ->when($ignoreReportId, fn ($q) => $q->where('id', '!=', $ignoreReportId))
                ->exists();

            if ($duplicateMachine) {
                $errors[] = "Ya existe un reporte registrado para esta máquina en la fecha {$reportDate} (turno {$shiftNormalized}).";
            }
        }

        $uniqueHoleIds = array_values(array_unique(array_filter(array_map('intval', $drillHoleIds))));

        if (! empty($uniqueHoleIds)) {
            $conflictingHoleIds = ShiftDrillingRun::query()
                ->whereIn('df_drill_hole_id', $uniqueHoleIds)
                ->whereHas('shiftReport', function ($query) use ($reportDate, $shiftNormalized, $ignoreReportId): void {
                    $query->whereDate('report_date', $reportDate)
                        ->where('shift', $shiftNormalized)
                        ->when($ignoreReportId, fn ($q) => $q->where('id', '!=', $ignoreReportId));
                })
                ->pluck('df_drill_hole_id')
                ->unique()
                ->all();

            if (! empty($conflictingHoleIds)) {
                $holeNames = DfDrillHole::query()
                    ->whereIn('id', $conflictingHoleIds)
                    ->pluck('nombre_barreno')
                    ->implode(', ');

                $errors[] = "Ya existe un reporte del turno {$shiftNormalized} en la fecha {$reportDate} para el barreno: {$holeNames}. No se permiten dos reportes del mismo día y turno para un mismo barreno.";
            }
        }

        return $errors;
    }

    /**
     * Full validation before submitting a shift report (implements phyRobot.py + 12h shift rules).
     *
     * @return array<int, string>
     */
    public function validateForSubmission(ShiftReport $report): array
    {
        $report->loadMissing([
            'contractor',
            'drillingRuns.drillHole',
            'activities.activity',
            'consumables.consumable',
            'casings',
        ]);

        $errors = [];

        // 1. Campos obligatorios de encabezado
        if (! $report->machine_id) {
            $errors[] = 'Debe seleccionar una máquina de barrenación.';
        }

        if (! $report->report_date) {
            $errors[] = 'La fecha del reporte es obligatoria.';
        }

        if (! in_array($report->shift, [ShiftReport::SHIFT_DIA, ShiftReport::SHIFT_NOCHE], true)) {
            $errors[] = 'El turno debe ser DIA o NOCHE.';
        }

        if ($report->dip === null || (float) $report->dip < -90 || (float) $report->dip > 90) {
            $errors[] = 'El ángulo (dip) es obligatorio y debe estar entre -90 y 90 grados.';
        }

        if ($report->azimuth === null || (float) $report->azimuth < 0 || (float) $report->azimuth > 360) {
            $errors[] = 'El azimut es obligatorio y debe estar entre 0 y 360 grados.';
        }

        // 2. Unicidad por máquina y por barreno en mismo día y turno
        $reportDateStr = $report->report_date?->format('Y-m-d');
        $holeIds = $report->drillingRuns->pluck('df_drill_hole_id')->filter()->all();
        $errors = [
            ...$errors,
            ...$this->validateUniqueness(
                machineId: $report->machine_id,
                reportDate: $reportDateStr,
                shift: $report->shift,
                drillHoleIds: $holeIds,
                ignoreReportId: $report->id,
            ),
        ];

        // 3. Medidor de flujo de agua (Galones y m3)
        if ($report->flowmeter_start_gal === null || $report->flowmeter_end_gal === null) {
            $errors[] = 'Las lecturas Desde y Hasta del medidor de flujo de agua son obligatorias.';
        } else {
            $startGal = (float) $report->flowmeter_start_gal;
            $endGal = (float) $report->flowmeter_end_gal;

            if ($startGal < 0 || $endGal < 0) {
                $errors[] = 'Las lecturas del medidor de agua no pueden ser negativas.';
            } elseif ($endGal < $startGal) {
                $errors[] = "La lectura 'Hasta' ({$endGal}) del medidor de agua no puede ser menor que 'Desde' ({$startGal}).";
            } elseif ($report->flowmeter_total_m3 !== null && $report->flowmeter_start_m3 !== null && $report->flowmeter_end_m3 !== null) {
                $calcM3 = (float) $report->flowmeter_end_m3 - (float) $report->flowmeter_start_m3;
                $repM3 = (float) $report->flowmeter_total_m3;

                if (abs($calcM3 - $repM3) > 0.1) {
                    $errors[] = "Inconsistencia en el consumo de agua (m³): calculado {$calcM3}, reportado {$repM3}.";
                }
            }
        }

        // 4. Diesel no negativo
        if ($report->diesel_liters !== null && (float) $report->diesel_liters < 0) {
            $errors[] = 'Los litros de diésel no pueden ser negativos.';
        }

        // 5. Horas de actividad: cuadre según esquema del contratista (12h, 14h o flexible 12/14)
        //    y candado interno de horas operativas <= 12.00 h (sin Viaje/Lunch).
        $totalReportedHours = 0.0;
        $operationalHours = 0.0;
        $hasProductiveDrillingHours = false;

        foreach ($report->activities as $shiftActivity) {
            $hours = (float) $shiftActivity->hours;
            if ($hours <= 0) {
                $errors[] = 'Todas las actividades registradas deben tener horas mayores a 0.';

                continue;
            }

            $totalReportedHours += $hours;

            if ($shiftActivity->activity?->counts_toward_shift_hours) {
                $operationalHours += $hours;
            }

            if ($shiftActivity->activity?->is_productive && $hours > 0) {
                $hasProductiveDrillingHours = true;
            }
        }

        $totalReportedHours = round($totalReportedHours, 2);
        $operationalHours = round($operationalHours, 2);

        if ($operationalHours > ShiftReport::REQUIRED_SHIFT_HOURS + 0.001) {
            $errors[] = sprintf(
                'Las horas operativas del turno no pueden superar %.2f h (actualmente: %.2f h).',
                ShiftReport::REQUIRED_SHIFT_HOURS,
                $operationalHours,
            );
        }

        $scheme = $report->contractor?->shift_hours_scheme ?? Contractor::SHIFT_HOURS_FLEXIBLE;

        $hoursMatchesScheme = match ($scheme) {
            Contractor::SHIFT_HOURS_EXACT_12 => abs($totalReportedHours - 12.0) <= 0.001,
            Contractor::SHIFT_HOURS_EXACT_14 => abs($totalReportedHours - 14.0) <= 0.001,
            default => abs($totalReportedHours - 12.0) <= 0.001 || abs($totalReportedHours - 14.0) <= 0.001,
        };

        if (! $hoursMatchesScheme) {
            $errors[] = match ($scheme) {
                Contractor::SHIFT_HOURS_EXACT_12 => sprintf(
                    'El total de horas del turno debe sumar exactamente 12.00 h (actualmente: %.2f h).',
                    $totalReportedHours,
                ),
                Contractor::SHIFT_HOURS_EXACT_14 => sprintf(
                    'El total de horas del turno debe sumar exactamente 14.00 h (actualmente: %.2f h).',
                    $totalReportedHours,
                ),
                default => sprintf(
                    'El total de horas del turno debe sumar 12.00 h o 14.00 h (actualmente: %.2f h).',
                    $totalReportedHours,
                ),
            };
        }

        // 6. Corridas de perforación y continuidad de barrenos (phyRobot.py)
        $drillingRuns = $report->drillingRuns->filter(
            fn (ShiftDrillingRun $run): bool => $run->run_type !== ShiftDrillingRun::TYPE_CASING,
        );

        if ($hasProductiveDrillingHours && $drillingRuns->isEmpty()) {
            $errors[] = 'Se registraron horas de perforación productiva, pero no se capturó ninguna corrida de avance de barreno.';
        }

        // Validar corridas de casing (solo rangos válidos, no alteran continuidad de perforación)
        foreach ($report->drillingRuns->where('run_type', ShiftDrillingRun::TYPE_CASING) as $casingRun) {
            $from = (float) $casingRun->from_depth;
            $to = (float) $casingRun->to_depth;

            if ($from < 0 || $to < 0) {
                $errors[] = 'Los límites de profundidad de casing no pueden ser negativos.';
            } elseif ($from >= $to) {
                $errors[] = "En casing, la profundidad 'Desde' ({$from}) debe ser menor que 'Hasta' ({$to}).";
            }
        }

        // Validar continuidad estricta por barreno para corridas de perforación
        $runsByHole = $drillingRuns->groupBy('df_drill_hole_id');

        foreach ($runsByHole as $holeId => $runs) {
            /** @var ?DfDrillHole $hole */
            $hole = $runs->first()?->drillHole ?? DfDrillHole::find($holeId);

            if (! $hole) {
                $errors[] = 'Una de las corridas de perforación hace referencia a un barreno inválido.';

                continue;
            }

            $orderedRuns = $runs->sortBy('from_depth')->values();
            $previousTo = $this->getLastConfirmedDepthBefore($hole, $reportDateStr, $report->shift, $report->id);

            $expectedFrom = $previousTo !== null
                ? $previousTo
                : round((float) $hole->start_depth, 2);

            foreach ($orderedRuns as $index => $run) {
                $from = round((float) $run->from_depth, 2);
                $to = round((float) $run->to_depth, 2);

                if ($from < 0 || $to < 0) {
                    $errors[] = "Barreno {$hole->nombre_barreno}: los límites de profundidad no pueden ser negativos.";

                    continue;
                }

                if ($from >= $to) {
                    $errors[] = "Barreno {$hole->nombre_barreno}: 'Desde' ({$from} m) debe ser menor que 'Hasta' ({$to} m).";

                    continue;
                }

                if ($index === 0) {
                    if ($previousTo === null) {
                        if (abs($from - $expectedFrom) > 0.001) {
                            $errors[] = "Barreno {$hole->nombre_barreno}: no tiene avances previos registrados y 'Desde' ({$from} m) debe iniciar en {$expectedFrom} m.";
                        }
                    } else {
                        if ($from < $expectedFrom - 0.001) {
                            $errors[] = "Barreno {$hole->nombre_barreno}: 'Desde' ({$from} m) es menor al último avance registrado ({$expectedFrom} m) — posible traslape.";
                        } elseif ($from > $expectedFrom + 0.001) {
                            $errors[] = "Barreno {$hole->nombre_barreno}: 'Desde' ({$from} m) no continúa desde el último 'Hasta' registrado ({$expectedFrom} m).";
                        }
                    }
                } else {
                    if (abs($from - $expectedFrom) > 0.001) {
                        $errors[] = "Barreno {$hole->nombre_barreno}: discontinuidad entre corridas dentro del mismo turno (esperado {$expectedFrom} m, capturado {$from} m).";
                    }
                }

                $expectedFrom = $to;
            }
        }

        return array_values(array_unique($errors));
    }

    /**
     * Gets the latest to_depth for a drill hole strictly prior to the given date & shift.
     */
    public function getLastConfirmedDepthBefore(
        DfDrillHole $hole,
        ?string $reportDate,
        ?string $shift,
        ?int $ignoreReportId = null,
    ): ?float {
        $query = ShiftDrillingRun::query()
            ->where('df_drill_hole_id', $hole->id)
            ->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING)
            ->whereHas('shiftReport', function ($q) use ($reportDate, $shift, $ignoreReportId): void {
                $q->whereIn('status', [
                    ShiftReport::STATUS_SUBMITTED,
                    ShiftReport::STATUS_APPROVED,
                ]);

                if ($ignoreReportId) {
                    $q->where('id', '!=', $ignoreReportId);
                }

                if ($reportDate) {
                    $q->where(function ($dateQuery) use ($reportDate, $shift): void {
                        $dateQuery->whereDate('report_date', '<', $reportDate);

                        if (strtoupper((string) $shift) === ShiftReport::SHIFT_NOCHE) {
                            $dateQuery->orWhere(function ($sameDay) use ($reportDate): void {
                                $sameDay->whereDate('report_date', '=', $reportDate)
                                    ->where('shift', ShiftReport::SHIFT_DIA);
                            });
                        }
                    });
                }
            });

        $maxTo = $query->max('to_depth');

        return $maxTo !== null ? round((float) $maxTo, 2) : null;
    }

    /**
     * Finds the most recent confirmed (submitted/approved) shift report for the exact machine
     * strictly prior to the given date & shift.
     *
     * Scoping by machine_id guarantees zero confusion when the same contractor drills
     * multiple drill holes simultaneously with different rigs.
     */
    public function findPreviousShiftReportForMachine(
        ?int $contractorId,
        int $machineId,
        string $reportDate,
        string $shift,
        ?int $ignoreReportId = null,
        bool $requireDrillingRun = false,
    ): ?ShiftReport {
        $shiftNormalized = strtoupper(trim($shift));

        return ShiftReport::query()
            ->with([
                'machine',
                'drillingRuns' => fn ($query) => $query
                    ->with('drillHole')
                    ->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING)
                    ->orderByDesc('id'),
            ])
            ->where('machine_id', $machineId)
            ->when($contractorId, fn ($q) => $q->where('contractor_id', $contractorId))
            ->whereIn('status', [
                ShiftReport::STATUS_SUBMITTED,
                ShiftReport::STATUS_APPROVED,
            ])
            ->when($ignoreReportId, fn ($q) => $q->where('id', '!=', $ignoreReportId))
            ->when(
                $requireDrillingRun,
                fn ($q) => $q->whereHas(
                    'drillingRuns',
                    fn ($runQuery) => $runQuery->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING),
                ),
            )
            ->where(function ($dateQuery) use ($reportDate, $shiftNormalized): void {
                $dateQuery->whereDate('report_date', '<', $reportDate);

                if ($shiftNormalized === ShiftReport::SHIFT_NOCHE) {
                    $dateQuery->orWhere(function ($sameDay) use ($reportDate): void {
                        $sameDay->whereDate('report_date', '=', $reportDate)
                            ->where('shift', ShiftReport::SHIFT_DIA);
                    });
                }
            })
            ->orderByDesc('report_date')
            ->orderByRaw("CASE WHEN shift = 'NOCHE' THEN 2 WHEN shift = 'DIA' THEN 1 ELSE 0 END DESC")
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Extracts safe continuity fields from the previous confirmed shift of the same machine
     * to pre-fill a new shift report (never pre-filling shift-specific progress, hours, crew, or consumables).
     *
     * @return array{
     *     source_report_id: int,
     *     source_date: string,
     *     source_shift: string,
     *     source_shift_label: string,
     *     machine_identifier: string,
     *     sede_id: ?int,
     *     proyecto_id: ?int,
     *     planilla: ?string,
     *     dip: ?float,
     *     azimuth: ?float,
     *     flowmeter_start_gal: ?float,
     *     flowmeter_start_m3: ?float,
     *     drilling_run: ?array{
     *         run_type: string,
     *         df_drill_hole_id: int,
     *         hole_name: string,
     *         diameter: string,
     *         from_depth: float,
     *     },
     * }|null
     */
    public function getPrefillDataFromPreviousShift(
        ?int $contractorId,
        int $machineId,
        string $reportDate,
        string $shift,
        ?int $ignoreReportId = null,
    ): ?array {
        $previousReport = $this->findPreviousShiftReportForMachine(
            contractorId: $contractorId,
            machineId: $machineId,
            reportDate: $reportDate,
            shift: $shift,
            ignoreReportId: $ignoreReportId,
        );

        if (! $previousReport) {
            return null;
        }

        $lastRun = $previousReport->drillingRuns->first();

        // Si el turno anterior fue 100% standby/mantenimiento sin corridas,
        // buscar el último barreno y diámetro perforados por esa misma máquina.
        if (! $lastRun) {
            $previousDrillingReport = $this->findPreviousShiftReportForMachine(
                contractorId: $contractorId,
                machineId: $machineId,
                reportDate: $reportDate,
                shift: $shift,
                ignoreReportId: $ignoreReportId,
                requireDrillingRun: true,
            );

            $lastRun = $previousDrillingReport?->drillingRuns->first();
        }

        $drillingRunPrefill = null;

        if ($lastRun && $lastRun->drillHole) {
            $confirmedDepth = $this->getLastConfirmedDepthBefore(
                hole: $lastRun->drillHole,
                reportDate: $reportDate,
                shift: $shift,
                ignoreReportId: $ignoreReportId,
            );

            $drillingRunPrefill = [
                'run_type' => $lastRun->run_type ?: ShiftDrillingRun::TYPE_DIAMANTE,
                'df_drill_hole_id' => $lastRun->df_drill_hole_id,
                'hole_name' => $lastRun->drillHole->nombre_barreno,
                'diameter' => $lastRun->diameter ?: 'HQ',
                'from_depth' => $confirmedDepth ?? round((float) $lastRun->to_depth, 2),
            ];
        }

        $flowStartGal = $previousReport->flowmeter_end_gal !== null
            ? round((float) $previousReport->flowmeter_end_gal, 2)
            : null;

        $flowStartM3 = $flowStartGal !== null
            ? round($flowStartGal * ShiftReport::GALLONS_TO_M3, 3)
            : null;

        return [
            'source_report_id' => $previousReport->id,
            'source_date' => $previousReport->report_date?->format('d/m/Y') ?? $reportDate,
            'source_shift' => $previousReport->shift,
            'source_shift_label' => ShiftReport::SHIFT_LABELS[$previousReport->shift] ?? $previousReport->shift,
            'machine_identifier' => $previousReport->machine?->identifier ?? (string) $machineId,
            'sede_id' => $previousReport->sede_id,
            'proyecto_id' => $previousReport->proyecto_id,
            'planilla' => $previousReport->planilla,
            'dip' => $previousReport->dip !== null ? (float) $previousReport->dip : null,
            'azimuth' => $previousReport->azimuth !== null ? (float) $previousReport->azimuth : null,
            'flowmeter_start_gal' => $flowStartGal,
            'flowmeter_start_m3' => $flowStartM3,
            'drilling_run' => $drillingRunPrefill,
        ];
    }

    /**
     * Submits a draft or rejected report after passing all strict validations.
     *
     * @throws ValidationException
     */
    public function submit(ShiftReport $report): ShiftReport
    {
        if (! $report->isEditableByContractor()) {
            throw ValidationException::withMessages([
                'status' => 'Solo se pueden enviar reportes en estado Borrador o Rechazado.',
            ]);
        }

        $errors = $this->validateForSubmission($report);

        if (! empty($errors)) {
            throw ValidationException::withMessages([
                'shift_report' => $errors,
            ]);
        }

        $report->update([
            'status' => ShiftReport::STATUS_SUBMITTED,
            'submitted_at' => now(),
            'validated_by' => null,
            'validated_at' => null,
            'validation_notes' => null,
        ]);

        $this->recalculateHolesForReport($report);
        $this->notifyTorexOnSubmit($report);

        return $report->refresh();
    }

    public function approve(ShiftReport $report, User $validator, ?string $notes = null): ShiftReport
    {
        if ($report->status !== ShiftReport::STATUS_SUBMITTED) {
            throw ValidationException::withMessages([
                'status' => 'Solo se pueden validar reportes en estado Enviado.',
            ]);
        }

        $report->update([
            'status' => ShiftReport::STATUS_APPROVED,
            'validated_by' => $validator->id,
            'validated_at' => now(),
            'validation_notes' => filled($notes) ? trim($notes) : null,
        ]);

        $this->recalculateHolesForReport($report);

        if ($report->creator) {
            Notification::make()
                ->title('Reporte de turno validado')
                ->body("Tu reporte del {$report->report_date?->format('d/m/Y')} ({$report->shift}) — Máquina {$report->machine?->identifier} fue validado por {$validator->name}.")
                ->success()
                ->sendToDatabase($report->creator);
        }

        return $report->refresh();
    }

    public function reject(ShiftReport $report, User $validator, string $reason): ShiftReport
    {
        $trimmedReason = trim($reason);

        if ($trimmedReason === '') {
            throw ValidationException::withMessages([
                'validation_notes' => 'Debe indicar el motivo del rechazo.',
            ]);
        }

        if (! in_array($report->status, [ShiftReport::STATUS_SUBMITTED, ShiftReport::STATUS_APPROVED], true)) {
            throw ValidationException::withMessages([
                'status' => 'Solo se pueden rechazar reportes enviados o validados.',
            ]);
        }

        $report->update([
            'status' => ShiftReport::STATUS_REJECTED,
            'validated_by' => $validator->id,
            'validated_at' => now(),
            'validation_notes' => $trimmedReason,
        ]);

        $this->recalculateHolesForReport($report);

        if ($report->creator) {
            Notification::make()
                ->title('Reporte de turno rechazado')
                ->body("Motivo: {$trimmedReason}")
                ->danger()
                ->sendToDatabase($report->creator);
        }

        return $report->refresh();
    }

    public function recalculateHolesForReport(ShiftReport $report): void
    {
        $holeIds = $report->drillingRuns()
            ->pluck('df_drill_hole_id')
            ->unique()
            ->filter();

        DfDrillHole::query()
            ->whereIn('id', $holeIds)
            ->get()
            ->each(fn (DfDrillHole $hole) => $hole->recalculateCurrentDepth());
    }

    protected function notifyTorexOnSubmit(ShiftReport $report): void
    {
        $recipients = User::query()
            ->whereNull('contractor_id')
            ->where('is_active', true)
            ->where('can_access_drillflow', true)
            ->whereHas('roles', fn ($q) => $q->whereIn('name', ['DF Admin', 'DF Geologo']))
            ->get()
            ->filter(function (User $user) use ($report): bool {
                if (! $report->proyecto_id) {
                    return true;
                }

                return $user->accessibleDrillFlowProyectoIds()->contains($report->proyecto_id);
            });

        if ($recipients->isEmpty()) {
            return;
        }

        Notification::make()
            ->title('Nuevo reporte de turno enviado')
            ->body("{$report->contractor?->name} — Máquina {$report->machine?->identifier} ({$report->report_date?->format('d/m/Y')} · {$report->shift}).")
            ->info()
            ->sendToDatabase($recipients);
    }
}

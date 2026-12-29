<?php

namespace App\Services\DrillFlow;

use App\Models\DrillFlow\DfDrillHole;
use App\Models\DrillFlow\ShiftDrillingRun;
use App\Models\DrillFlow\ShiftReport;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DrillFlowExportService
{
    public function __construct(
        protected DrillFlowMetricsService $metrics,
    ) {}

    public function buildDrillHoleDossierSpreadsheet(
        DfDrillHole $hole,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): Spreadsheet {
        $hole->loadMissing(['sede', 'proyecto', 'contractor', 'coreflowDrillHole']);
        $summary = $this->metrics->getDrillHoleSummary($hole, $dateFrom, $dateTo);
        $consumables = $this->metrics->getDrillHoleConsumablesSummary($hole, $dateFrom, $dateTo);
        $activities = $this->metrics->getDrillHoleActivitiesBreakdown($hole, $dateFrom, $dateTo);
        $reportIds = $this->metrics->getDistinctReportIdsForHole($hole, $dateFrom, $dateTo);

        $spreadsheet = new Spreadsheet;

        // Hoja 1: Resumen del Barreno
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Resumen Barreno');
        $rows = [
            ['Campo', 'Valor'],
            ['Barreno', $hole->nombre_barreno],
            ['Distrito (Sede)', $hole->sede?->name ?? '—'],
            ['Proyecto', $hole->proyecto?->nombre ?? 'Sin proyecto'],
            ['Contratista', $hole->contractor?->name ?? '—'],
            ['Estatus', DfDrillHole::STATUS_LABELS[$hole->status] ?? $hole->status],
            ['Periodo Consultado', ($dateFrom ?: 'Inicio').' a '.($dateTo ?: 'Actual')],
            ['Avance Actual (m)', $summary['current_depth']],
            ['Profundidad Planeada (m)', $summary['planned_depth'] ?? '—'],
            ['Metros Perforados en Periodo (m)', $summary['total_meters']],
            ['Metros Validados (m)', $summary['approved_meters']],
            ['Metros Pendientes de Validar (m)', $summary['pending_meters']],
            ['Turnos Reportados', $summary['shifts_count']],
            ['Agua Acumulada (m³)', $summary['water_m3']],
            ['Agua Acumulada (Galones)', $summary['water_gal']],
            ['Diésel Acumulado (L)', $summary['diesel_liters']],
            ['Diésel Promedio (L/m)', $summary['diesel_per_meter']],
            ['Horas Productivas (h)', $summary['productive_hours']],
            ['Horas No Productivas (h)', $summary['non_productive_hours']],
            ['Eficiencia Operativa (%)', $summary['efficiency_pct']],
            ['Promedio m / Turno', $summary['avg_meters_per_shift']],
        ];
        $sheet->fromArray($rows, null, 'A1');
        $this->styleHeaderRow($sheet, 'A1:B1');

        // Hoja 2: Corridas por Turno
        $runsSheet = $spreadsheet->createSheet();
        $runsSheet->setTitle('Corridas por Turno');
        $runsHeader = ['Fecha', 'Turno', 'Máquina', 'Tipo', 'Medida', 'De (m)', 'A (m)', 'Avance (m)', 'Agua Turno (m³)', 'Diésel Turno (L)', 'Estado'];
        $runsRows = [$runsHeader];

        if ($reportIds->isNotEmpty()) {
            $runs = ShiftDrillingRun::query()
                ->where('df_drill_hole_id', $hole->id)
                ->whereIn('shift_report_id', $reportIds)
                ->with(['shiftReport.machine'])
                ->get()
                ->sortBy(fn (ShiftDrillingRun $r): string => ($r->shiftReport?->report_date?->format('Y-m-d') ?? '').'-'.($r->shiftReport?->shift === ShiftReport::SHIFT_DIA ? '1' : '2'));

            foreach ($runs as $run) {
                $rep = $run->shiftReport;
                $runsRows[] = [
                    $rep?->report_date?->format('Y-m-d') ?? '',
                    $rep?->shift ?? '',
                    $rep?->machine?->identifier ?? '',
                    ShiftDrillingRun::TYPE_LABELS[$run->run_type] ?? $run->run_type,
                    $run->diameter,
                    (float) $run->from_depth,
                    (float) $run->to_depth,
                    (float) $run->advance,
                    (float) ($rep?->flowmeter_total_m3 ?? 0),
                    (float) ($rep?->diesel_liters ?? 0),
                    ShiftReport::STATUS_LABELS[$rep?->status ?? ''] ?? ($rep?->status ?? ''),
                ];
            }
        }
        $runsSheet->fromArray($runsRows, null, 'A1');
        $this->styleHeaderRow($runsSheet, 'A1:K1');

        // Hoja 3: Consumibles y Horas
        $consSheet = $spreadsheet->createSheet();
        $consSheet->setTitle('Consumibles y Horas');
        $consRows = [['Código', 'Aditivo / Consumible', 'Marca', 'Presentación', 'Cantidad Total']];
        foreach ($consumables as $item) {
            $consRows[] = [
                $item['code'],
                $item['name'],
                $item['brand'],
                $item['presentation'],
                $item['total_quantity'],
            ];
        }
        $consRows[] = [];
        $consRows[] = ['Código', 'Actividad', 'Categoría', 'Cuenta en 12h', 'Horas Acumuladas'];
        $actHeaderRowIndex = count($consRows);
        foreach ($activities as $act) {
            $consRows[] = [
                $act['code'],
                $act['name'],
                $act['category'],
                $act['counts_toward_shift_hours'] ? 'Sí' : 'No (Informativa)',
                $act['hours'],
            ];
        }
        $consSheet->fromArray($consRows, null, 'A1');
        $this->styleHeaderRow($consSheet, 'A1:E1');
        $this->styleHeaderRow($consSheet, "A{$actHeaderRowIndex}:E{$actHeaderRowIndex}");

        $this->autoSizeAllSheets($spreadsheet);

        return $spreadsheet;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function buildDrillHolesSummarySpreadsheet(User $user, array $filters = []): Spreadsheet
    {
        $dateFrom = $filters['date_from'] ?? null;
        $dateTo = $filters['date_to'] ?? null;
        $onlyApproved = (bool) ($filters['only_approved'] ?? false);

        $holesQuery = DfDrillHole::query()->with(['sede', 'proyecto', 'contractor', 'coreflowDrillHole']);

        if ($user->isContractor()) {
            $holesQuery->where('contractor_id', $user->contractor_id);
        } else {
            if (! empty($filters['contractor_id'])) {
                $holesQuery->where('contractor_id', (int) $filters['contractor_id']);
            }

            $hasGlobal = (bool) $user->df_all_projects
                || $user->hasRole(config('filament-shield.super_admin.name', 'super_admin'));

            if (! $hasGlobal) {
                $proyectoIds = $user->accessibleDrillFlowProyectoIds();
                $holesQuery->where(function (Builder $q) use ($proyectoIds): void {
                    $q->whereNull('proyecto_id')
                        ->orWhereIn('proyecto_id', $proyectoIds);
                });
            }
        }

        if (! empty($filters['proyecto_id'])) {
            $holesQuery->where('proyecto_id', (int) $filters['proyecto_id']);
        }

        if ($dateFrom || $dateTo) {
            $statuses = $this->metrics->activeStatuses($onlyApproved);
            $holesQuery->whereHas('drillingRuns.shiftReport', function (Builder $q) use ($statuses, $dateFrom, $dateTo): void {
                $q->whereIn('status', $statuses)
                    ->when($dateFrom, fn (Builder $sub) => $sub->whereDate('report_date', '>=', $dateFrom))
                    ->when($dateTo, fn (Builder $sub) => $sub->whereDate('report_date', '<=', $dateTo));
            });
        }

        $holes = $holesQuery->orderBy('nombre_barreno')->get();

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Resumen Barrenos');

        $rows = [[
            'Barreno',
            'Distrito',
            'Proyecto',
            'Contratista',
            'Estatus',
            'Avance Actual (m)',
            'Planeado (m)',
            'Metros Periodo (m)',
            'Validados (m)',
            'Pendientes (m)',
            'Agua Acum. (m³)',
            'Diésel Acum. (L)',
            'Horas Prod. (h)',
            'Horas No Prod. (h)',
            'Eficiencia (%)',
            'Turnos',
            'Último Reporte',
        ]];

        foreach ($holes as $hole) {
            $summary = $this->metrics->getDrillHoleSummary($hole, $dateFrom, $dateTo, $onlyApproved);
            $rows[] = [
                $hole->nombre_barreno,
                $hole->sede?->name ?? '—',
                $hole->proyecto?->nombre ?? 'Sin proyecto',
                $hole->contractor?->name ?? '—',
                DfDrillHole::STATUS_LABELS[$hole->status] ?? $hole->status,
                $summary['current_depth'],
                $summary['planned_depth'] ?? '',
                $summary['total_meters'],
                $summary['approved_meters'],
                $summary['pending_meters'],
                $summary['water_m3'],
                $summary['diesel_liters'],
                $summary['productive_hours'],
                $summary['non_productive_hours'],
                $summary['efficiency_pct'],
                $summary['shifts_count'],
                $summary['last_report_date'] ? $summary['last_report_date']->format('Y-m-d').' '.$summary['last_report_shift'] : '—',
            ];
        }

        $sheet->fromArray($rows, null, 'A1');
        $this->styleHeaderRow($sheet, 'A1:Q1');
        $this->autoSizeAllSheets($spreadsheet);

        return $spreadsheet;
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function buildShiftReportsSpreadsheet(User $user, array $filters = []): Spreadsheet
    {
        $query = ShiftReport::query()
            ->with(['contractor', 'sede', 'proyecto', 'machine', 'drillingRuns.drillHole', 'activities.activity'])
            ->orderByDesc('report_date')
            ->orderByDesc('id');

        if ($user->isContractor()) {
            $query->where('contractor_id', $user->contractor_id);
        } else {
            if (! empty($filters['contractor_id'])) {
                $query->where('contractor_id', (int) $filters['contractor_id']);
            }

            $hasGlobal = (bool) $user->df_all_projects
                || $user->hasRole(config('filament-shield.super_admin.name', 'super_admin'));

            if (! $hasGlobal) {
                $proyectoIds = $user->accessibleDrillFlowProyectoIds();
                $query->where(function (Builder $q) use ($proyectoIds): void {
                    $q->whereNull('proyecto_id')
                        ->orWhereIn('proyecto_id', $proyectoIds);
                });
            }
        }

        if (! empty($filters['proyecto_id'])) {
            $query->where('proyecto_id', (int) $filters['proyecto_id']);
        }

        if (! empty($filters['date_from'])) {
            $query->whereDate('report_date', '>=', $filters['date_from']);
        }

        if (! empty($filters['date_to'])) {
            $query->whereDate('report_date', '<=', $filters['date_to']);
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $reports = $query->get();

        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Reportes de Turno');

        $rows = [[
            'Fecha',
            'Turno',
            'Contratista',
            'Distrito',
            'Proyecto',
            'Máquina',
            'Barreno(s)',
            'Avance (m)',
            'Agua (Gal)',
            'Agua (m³)',
            'Diésel (L)',
            'Horas Boleta (h)',
            'Horas Operativas (h)',
            'Estado',
            'Observaciones',
        ]];

        foreach ($reports as $report) {
            $holeNames = $report->drillingRuns
                ->pluck('drillHole.nombre_barreno')
                ->filter()
                ->unique()
                ->implode(', ');

            $rows[] = [
                $report->report_date?->format('Y-m-d') ?? '',
                $report->shift,
                $report->contractor?->name ?? '—',
                $report->sede?->name ?? '—',
                $report->proyecto?->nombre ?? '—',
                $report->machine?->identifier ?? '—',
                $holeNames ?: 'Sin perforación',
                $report->total_drilled_meters,
                (float) ($report->flowmeter_total_gal ?? 0),
                (float) ($report->flowmeter_total_m3 ?? 0),
                (float) ($report->diesel_liters ?? 0),
                $report->total_reported_hours,
                $report->effective_shift_hours,
                ShiftReport::STATUS_LABELS[$report->status] ?? $report->status,
                $report->validation_notes ?? '',
            ];
        }

        $sheet->fromArray($rows, null, 'A1');
        $this->styleHeaderRow($sheet, 'A1:O1');
        $this->autoSizeAllSheets($spreadsheet);

        return $spreadsheet;
    }

    public function downloadDrillHoleDossier(
        DfDrillHole $hole,
        ?string $dateFrom = null,
        ?string $dateTo = null,
    ): StreamedResponse {
        $spreadsheet = $this->buildDrillHoleDossierSpreadsheet($hole, $dateFrom, $dateTo);
        $filename = "expediente_{$hole->nombre_barreno}_".now()->format('Ymd_His').'.xlsx';

        return $this->streamSpreadsheet($spreadsheet, $filename);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function downloadDrillHolesSummary(User $user, array $filters = []): StreamedResponse
    {
        $spreadsheet = $this->buildDrillHolesSummarySpreadsheet($user, $filters);
        $filename = 'seguimiento_barrenos_'.now()->format('Ymd_His').'.xlsx';

        return $this->streamSpreadsheet($spreadsheet, $filename);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function downloadShiftReports(User $user, array $filters = []): StreamedResponse
    {
        $spreadsheet = $this->buildShiftReportsSpreadsheet($user, $filters);
        $filename = 'reportes_turno_drillflow_'.now()->format('Ymd_His').'.xlsx';

        return $this->streamSpreadsheet($spreadsheet, $filename);
    }

    protected function streamSpreadsheet(Spreadsheet $spreadsheet, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($spreadsheet): void {
            $writer = new Xlsx($spreadsheet);
            $writer->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    protected function styleHeaderRow(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, string $range): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => '0369A1'],
            ],
        ]);
    }

    protected function autoSizeAllSheets(Spreadsheet $spreadsheet): void
    {
        foreach ($spreadsheet->getAllSheets() as $sheet) {
            foreach ($sheet->getColumnIterator() as $column) {
                $sheet->getColumnDimension($column->getColumnIndex())->setAutoSize(true);
            }
        }
    }
}

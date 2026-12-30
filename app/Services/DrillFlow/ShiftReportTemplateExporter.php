<?php

declare(strict_types=1);

namespace App\Services\DrillFlow;

use App\Models\DrillFlow\ShiftReport;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ShiftReportTemplateExporter
{
    public function __construct(
        protected ShiftReportTemplateDataBuilder $dataBuilder,
        protected ShiftReportTemplateResolver $resolver,
    ) {}

    /**
     * Busca el reporte del turno hermano (DIA <-> NOCHE) para la misma máquina, contratista y fecha.
     */
    public function findSiblingReport(ShiftReport $report): ?ShiftReport
    {
        if (! $report->report_date || ! $report->machine_id) {
            return null;
        }

        $otherShift = $report->shift === ShiftReport::SHIFT_DIA
            ? ShiftReport::SHIFT_NOCHE
            : ShiftReport::SHIFT_DIA;

        return ShiftReport::query()
            ->where('contractor_id', $report->contractor_id)
            ->where('machine_id', $report->machine_id)
            ->whereDate('report_date', $report->report_date->format('Y-m-d'))
            ->where('shift', $otherShift)
            ->orderByRaw("CASE WHEN status = ? THEN 1 ELSE 0 END ASC", [ShiftReport::STATUS_REJECTED])
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Genera el libro Excel con ÚNICAMENTE la pestaña correspondiente al turno del reporte (Opción A).
     */
    public function buildSingleShiftSpreadsheet(ShiftReport $report, ?string $profileOverride = null): Spreadsheet
    {
        $resolved = $this->resolver->resolve($report, $profileOverride);
        $spreadsheet = IOFactory::load($resolved['template_path']);
        $map = $resolved['map'];

        $targetSheetName = $this->resolveSheetName($report->shift, $map);
        $targetSheet = $spreadsheet->getSheetByName($targetSheetName);

        if (! $targetSheet) {
            throw new RuntimeException("La plantilla no contiene la hoja '{$targetSheetName}'.");
        }

        $data = $this->dataBuilder->build($report);
        $this->fillSheet($targetSheet, $data, $map);

        // Conservar únicamente la hoja del turno solicitado
        for ($i = $spreadsheet->getSheetCount() - 1; $i >= 0; $i--) {
            $sheet = $spreadsheet->getSheet($i);
            if ($sheet->getTitle() !== $targetSheetName) {
                $spreadsheet->removeSheetByIndex($i);
            }
        }

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /**
     * Genera el libro Excel con ambas pestañas (DIA y NOCHE) del mismo día y máquina.
     */
    public function buildDailyPairSpreadsheet(
        ShiftReport $primaryReport,
        ?ShiftReport $siblingReport = null,
        ?string $profileOverride = null,
    ): Spreadsheet {
        $siblingReport ??= $this->findSiblingReport($primaryReport);

        if (! $siblingReport) {
            return $this->buildSingleShiftSpreadsheet($primaryReport, $profileOverride);
        }

        $resolved = $this->resolver->resolve($primaryReport, $profileOverride);
        $spreadsheet = IOFactory::load($resolved['template_path']);
        $map = $resolved['map'];

        foreach ([$primaryReport, $siblingReport] as $shiftReport) {
            $sheetName = $this->resolveSheetName($shiftReport->shift, $map);
            $sheet = $spreadsheet->getSheetByName($sheetName);

            if (! $sheet) {
                throw new RuntimeException("La plantilla no contiene la hoja '{$sheetName}'.");
            }

            $data = $this->dataBuilder->build($shiftReport);
            $this->fillSheet($sheet, $data, $map);
        }

        $primarySheetName = $this->resolveSheetName($primaryReport->shift, $map);
        $primarySheet = $spreadsheet->getSheetByName($primarySheetName);
        if ($primarySheet) {
            $spreadsheet->setActiveSheetIndex($spreadsheet->getIndex($primarySheet));
        }

        return $spreadsheet;
    }

    public function downloadSingleShift(ShiftReport $report, ?string $profileOverride = null): StreamedResponse
    {
        $spreadsheet = $this->buildSingleShiftSpreadsheet($report, $profileOverride);
        $filename = $this->buildFilename($report, false);

        return $this->streamSpreadsheet($spreadsheet, $filename);
    }

    public function downloadDailyPair(
        ShiftReport $primaryReport,
        ?ShiftReport $siblingReport = null,
        ?string $profileOverride = null,
    ): StreamedResponse {
        $siblingReport ??= $this->findSiblingReport($primaryReport);
        $spreadsheet = $this->buildDailyPairSpreadsheet($primaryReport, $siblingReport, $profileOverride);
        $filename = $this->buildFilename($primaryReport, $siblingReport !== null);

        return $this->streamSpreadsheet($spreadsheet, $filename);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $map
     */
    protected function fillSheet(Worksheet $sheet, array $data, array $map): void
    {
        // Remover logo de plantilla de muestra (ej. CANMEX) en el perfil genérico
        if ((bool) ($map['remove_existing_drawings'] ?? false)) {
            $sheet->getDrawingCollection()->exchangeArray([]);
        }

        // Limpiar rellenos de resaltado (ej. amarillo #FFFFFF00) conservando encabezados oscuros legibles
        $clearFillColors = (array) ($map['clear_fill_colors'] ?? []);
        if ($clearFillColors !== []) {
            $this->clearFillColors($sheet, $clearFillColors);
        }

        $overflowNotes = [];

        // 1. Campos escalares (sin sobrescribir celdas con fórmula como V16, J18, P18, V18, Z28)
        $scalarCoords = (array) ($map['scalars'] ?? []);
        $scalarValues = (array) ($data['scalars'] ?? []);

        foreach ($scalarValues as $field => $value) {
            if ($field === 'comments' || ! isset($scalarCoords[$field])) {
                continue;
            }

            if ($value === null || $value === '') {
                continue;
            }

            $sheet->setCellValue((string) $scalarCoords[$field], $value);
        }

        // 2. Corridas de perforación
        $this->fillTableRows(
            sheet: $sheet,
            rows: (array) ($data['drilling_runs'] ?? []),
            tableConfig: (array) ($map['drilling_runs'] ?? []),
            overflowLabel: 'Corridas adicionales',
            overflowFormatter: fn (array $r): string => sprintf(
                '%s %s (%s): %s → %s m (Avance %s m)',
                $r['hole_name'] ?: 'Barreno',
                $r['diameter'] ?? '',
                $r['type'] ?? '',
                $r['from_depth'] ?? '0',
                $r['to_depth'] ?? '0',
                $r['advance'] ?? '0',
            ),
            overflowNotes: $overflowNotes,
        );

        // 3. Casing instalado
        $this->fillTableRows(
            sheet: $sheet,
            rows: (array) ($data['casings'] ?? []),
            tableConfig: (array) ($map['casings'] ?? []),
            overflowLabel: 'Casing adicional',
            overflowFormatter: fn (array $c): string => sprintf(
                '%s: %s → %s m (Total %s m)',
                $c['diameter'] ?? '',
                $c['from_depth'] ?? '0',
                $c['to_depth'] ?? '0',
                $c['total_length'] ?? '0',
            ),
            overflowNotes: $overflowNotes,
        );

        // 4. Horas de actividad
        $activityMap = (array) ($map['activities'] ?? []);
        $unmappedActivities = [];

        foreach ((array) ($data['activities'] ?? []) as $act) {
            $key = (string) ($act['key'] ?? '');
            $hours = (float) ($act['hours'] ?? 0);

            if ($hours <= 0) {
                continue;
            }

            if (isset($activityMap[$key])) {
                $cell = (string) $activityMap[$key];
                $current = $sheet->getCell($cell)->getValue();
                $sum = is_numeric($current) ? round((float) $current + $hours, 2) : $hours;
                $sheet->setCellValue($cell, $sum);
            } else {
                $noteSuffix = ! empty($act['notes']) ? ' ('.implode('; ', (array) $act['notes']).')' : '';
                $unmappedActivities[] = sprintf('%s: %.2f h%s', (string) ($act['label'] ?? $key), $hours, $noteSuffix);
            }
        }

        if ($unmappedActivities !== []) {
            $overflowNotes[] = 'Otras actividades registradas: '.implode(' | ', $unmappedActivities);
        }

        // 5. Equipo de perforación (Cuadrilla)
        $crewConfig = (array) ($map['crew'] ?? []);
        $crewData = (array) ($data['crew'] ?? []);

        foreach (['supervisor', 'perforista'] as $role) {
            $member = $crewData[$role] ?? null;
            $roleCoords = (array) ($crewConfig[$role] ?? []);

            if (is_array($member) && filled($member['name'] ?? null)) {
                if (isset($roleCoords['name'])) {
                    $sheet->setCellValue((string) $roleCoords['name'], $member['name']);
                }
                if (isset($roleCoords['hours']) && ($member['hours'] ?? null) !== null) {
                    $sheet->setCellValue((string) $roleCoords['hours'], $member['hours']);
                }
            }
        }

        $ayudanteSlots = (array) ($crewConfig['ayudantes'] ?? []);
        $ayudantes = (array) ($crewData['ayudantes'] ?? []);
        $extraCrew = (array) ($crewData['extra'] ?? []);

        foreach ($ayudantes as $idx => $ayudante) {
            if (isset($ayudanteSlots[$idx])) {
                $slot = (array) $ayudanteSlots[$idx];
                if (isset($slot['name']) && filled($ayudante['name'] ?? null)) {
                    $sheet->setCellValue((string) $slot['name'], $ayudante['name']);
                }
                if (isset($slot['hours']) && ($ayudante['hours'] ?? null) !== null) {
                    $sheet->setCellValue((string) $slot['hours'], $ayudante['hours']);
                }
            } else {
                $extraCrew[] = $ayudante;
            }
        }

        if ($extraCrew !== []) {
            $formatted = array_map(
                fn (array $m): string => sprintf(
                    '%s (%s%s)',
                    (string) ($m['name'] ?? ''),
                    (string) ($m['role'] ?? ''),
                    isset($m['hours']) ? ", {$m['hours']} h" : '',
                ),
                $extraCrew,
            );
            $overflowNotes[] = 'Personal adicional: '.implode(', ', $formatted);
        }

        // 6. Gyro Surveys y Gyro SPT
        $gyroConfig = (array) ($map['gyro'] ?? []);
        $gyroData = (array) ($data['gyro'] ?? []);

        $this->fillCellList($sheet, (array) ($gyroData['surveys'] ?? []), (array) ($gyroConfig['surveys'] ?? []), 'Gyro Surveys adicionales', $overflowNotes);
        $this->fillCellList($sheet, (array) ($gyroData['spt'] ?? []), (array) ($gyroConfig['spt'] ?? []), 'Gyro SPT adicionales', $overflowNotes);

        // 7. Consumo de brocas / herramienta
        $this->fillTableRows(
            sheet: $sheet,
            rows: (array) ($data['bit_usages'] ?? []),
            tableConfig: (array) ($map['bit_usages'] ?? []),
            overflowLabel: 'Brocas / herramientas adicionales',
            overflowFormatter: fn (array $b): string => trim(sprintf(
                '%s %s (%s → %s m) %s',
                $b['serial_number'] ?? '',
                $b['diameter'] ?? '',
                $b['from_depth'] ?? '—',
                $b['to_depth'] ?? '—',
                $b['other_tools'] ?? '',
            )),
            overflowNotes: $overflowNotes,
        );

        // 8. Aditivos (3 bloques x 3 filas = 9 slots)
        $additiveSlots = (array) ($map['additives'] ?? []);
        $additives = (array) ($data['additives'] ?? []);
        $overflowAdditives = [];

        foreach ($additives as $idx => $additive) {
            if (isset($additiveSlots[$idx])) {
                $slot = (array) $additiveSlots[$idx];
                if (isset($slot['product']) && filled($additive['product'] ?? null)) {
                    $sheet->setCellValue((string) $slot['product'], $additive['product']);
                }
                if (isset($slot['quantity']) && ($additive['quantity'] ?? null) !== null) {
                    $sheet->setCellValue((string) $slot['quantity'], $additive['quantity']);
                }
            } else {
                $overflowAdditives[] = sprintf('%s: %s', (string) ($additive['product'] ?? ''), (string) ($additive['quantity'] ?? ''));
            }
        }

        if ($overflowAdditives !== []) {
            $overflowNotes[] = 'Aditivos adicionales: '.implode(' | ', $overflowAdditives);
        }

        // 9. Comentarios consolidados (comentarios + equipo perdido + desbordamientos)
        $commentParts = [];
        if (filled($data['comments'] ?? null)) {
            $commentParts[] = (string) $data['comments'];
        }
        if (filled($data['lost_equipment_notes'] ?? null)) {
            $commentParts[] = 'EQUIPO PERDIDO EN EL BARRENO: '.$data['lost_equipment_notes'];
        }
        foreach ($overflowNotes as $note) {
            $commentParts[] = $note;
        }

        if ($commentParts !== [] && isset($scalarCoords['comments'])) {
            $commentCell = (string) $scalarCoords['comments'];
            $sheet->setCellValue($commentCell, implode("\n", $commentParts));
            $sheet->getStyle($commentCell)->getAlignment()->setWrapText(true);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $tableConfig
     * @param  callable(array<string, mixed>): string  $overflowFormatter
     * @param  list<string>  $overflowNotes
     */
    private function fillTableRows(
        Worksheet $sheet,
        array $rows,
        array $tableConfig,
        string $overflowLabel,
        callable $overflowFormatter,
        array &$overflowNotes,
    ): void {
        $startRow = (int) ($tableConfig['start_row'] ?? 0);
        $maxRows = (int) ($tableConfig['max_rows'] ?? 0);
        $columns = (array) ($tableConfig['columns'] ?? []);

        if ($startRow <= 0 || $maxRows <= 0 || $columns === []) {
            return;
        }

        $overflow = [];

        foreach ($rows as $index => $row) {
            if ($index < $maxRows) {
                $rowNumber = $startRow + $index;

                foreach ($columns as $field => $colLetter) {
                    $value = $row[$field] ?? null;
                    if ($value === null || $value === '') {
                        continue;
                    }

                    $sheet->setCellValue("{$colLetter}{$rowNumber}", $value);
                }
            } else {
                $overflow[] = $overflowFormatter($row);
            }
        }

        if ($overflow !== []) {
            $overflowNotes[] = "{$overflowLabel}: ".implode(' | ', $overflow);
        }
    }

    /**
     * @param  list<string>  $lines
     * @param  list<string>  $cells
     * @param  list<string>  $overflowNotes
     */
    private function fillCellList(
        Worksheet $sheet,
        array $lines,
        array $cells,
        string $overflowLabel,
        array &$overflowNotes,
    ): void {
        $overflow = [];

        foreach ($lines as $idx => $line) {
            if (isset($cells[$idx])) {
                $sheet->setCellValue((string) $cells[$idx], $line);
            } else {
                $overflow[] = $line;
            }
        }

        if ($overflow !== []) {
            $overflowNotes[] = "{$overflowLabel}: ".implode(' | ', $overflow);
        }
    }

    /**
     * Limpia el relleno de las celdas cuyo color ARGB coincida con la lista indicada.
     *
     * @param  array<int, string>  $argbColors
     */
    private function clearFillColors(Worksheet $sheet, array $argbColors): void
    {
        $targets = array_map(static fn (string $c): string => strtoupper(trim($c)), $argbColors);

        foreach ($sheet->getCoordinates() as $coord) {
            $fill = $sheet->getStyle($coord)->getFill();

            if ($fill->getFillType() === Fill::FILL_NONE) {
                continue;
            }

            $startColor = strtoupper((string) $fill->getStartColor()->getARGB());

            if (in_array($startColor, $targets, true)) {
                $fill->setFillType(Fill::FILL_NONE);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $map
     */
    private function resolveSheetName(?string $shift, array $map): string
    {
        $normalizedShift = strtoupper(trim((string) ($shift ?? ShiftReport::SHIFT_DIA)));
        $sheetsMap = (array) ($map['sheets'] ?? []);

        return (string) ($sheetsMap[$normalizedShift] ?? $normalizedShift);
    }

    private function buildFilename(ShiftReport $report, bool $isDailyPair): string
    {
        $report->loadMissing(['contractor', 'machine']);

        $contractorCode = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($report->contractor?->code ?? 'DF')) ?: 'DF';
        $machineId = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($report->machine?->identifier ?? 'MAQ')) ?: 'MAQ';
        $date = $report->report_date?->format('Ymd') ?? now()->format('Ymd');
        $shiftSuffix = $isDailyPair ? 'DIA_NOCHE' : strtoupper((string) ($report->shift ?? 'DIA'));

        return "Boleta_{$contractorCode}_{$machineId}_{$date}_{$shiftSuffix}.xlsx";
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
}

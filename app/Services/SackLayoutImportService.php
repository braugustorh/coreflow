<?php

namespace App\Services;

use App\Models\DrillHoleSample;
use App\Models\SampleSetting;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderSackItem;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Exception as ReaderException;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Symfony\Component\HttpFoundation\File\File as SymfonyFile;

class SackLayoutImportService
{
    public function __construct(
        private readonly SackFormGeneratorService $sackFormGeneratorService,
    ) {
    }

    /**
     * Analiza todo el archivo Excel en una sola pasada y retorna un diagnóstico completo
     * con todos los errores bloqueantes (incluyendo costal y celda exacta) y advertencias de peso.
     *
     * @return array<string, mixed>
     */
    public function analyzeExcel(WorkOrder $workOrder, string $filePath, ?User $user = null): array
    {
        $expectedCount = DrillHoleSample::where('work_order_id', $workOrder->id)->count();

        // 1. Validaciones fatales tempranas (permisos, archivo ilegible, WO distinta o WO sin muestras)
        $lockReason = $workOrder->getSackLayoutLockReason($user);
        if ($lockReason !== null) {
            return $this->buildFatalReport($workOrder, $lockReason, null, $expectedCount);
        }

        if ($filePath === '' || ! file_exists($filePath)) {
            return $this->buildFatalReport(
                $workOrder,
                'No se encontró el archivo Excel seleccionado en el servidor.',
                null,
                $expectedCount
            );
        }

        try {
            $spreadsheet = IOFactory::load($filePath);
        } catch (ReaderException|\Throwable) {
            return $this->buildFatalReport(
                $workOrder,
                'El archivo seleccionado no es un documento Excel válido (.xlsx / .xls).',
                null,
                $expectedCount
            );
        }

        $sheet       = $spreadsheet->getActiveSheet();
        $excelWoCode = $this->extractWorkOrderCode($sheet);

        if ($this->normalizeCode($excelWoCode) === '') {
            return $this->buildFatalReport(
                $workOrder,
                'No se encontró el código de Work Order en la celda E2 de la plantilla.',
                null,
                $expectedCount
            );
        }

        if ($this->normalizeCode($excelWoCode) !== $this->normalizeCode((string) $workOrder->work_order_code)) {
            return $this->buildFatalReport(
                $workOrder,
                "La plantilla pertenece a la Work Order '{$excelWoCode}', que no coincide con la orden actual '{$workOrder->work_order_code}'.",
                $excelWoCode,
                $expectedCount
            );
        }

        $woSamples = DrillHoleSample::where('work_order_id', $workOrder->id)
            ->with(['barreno', 'duplicateSample'])
            ->get();

        if ($woSamples->isEmpty()) {
            return $this->buildFatalReport(
                $workOrder,
                'La Work Order no tiene muestras asignadas.',
                $excelWoCode,
                0
            );
        }

        $samplesByNormalizedCode = [];
        foreach ($woSamples as $sample) {
            $samplesByNormalizedCode[$this->normalizeCode((string) $sample->sample_number)] = $sample;
        }

        // 2. Escaneo completo de la cuadrícula de costales (sin detenerse en el primer error)
        $grid = $this->parseSacksDetailedFromSheet($sheet);

        if ($grid['fatal_error'] !== null) {
            return $this->buildFatalReport(
                $workOrder,
                $grid['fatal_error'],
                $excelWoCode,
                $woSamples->count()
            );
        }

        $parsedSacks       = $grid['sacks'];
        $duplicateHeaders  = $grid['duplicate_headers'];
        $discontinuousSacks = $grid['discontinuous_sacks'];

        // 3. Revisión completa de muestras (ajenas, duplicadas, faltantes y filas válidas)
        $occurrencesByNorm  = [];
        $foreignSamples     = [];
        $matchedSampleIds   = [];
        $rowsToInsert       = [];
        $totalSamplesFound  = 0;

        foreach ($parsedSacks as $sackNum => $entries) {
            foreach ($entries as $posIdx => $entry) {
                $totalSamplesFound++;
                $rawCode = $entry['code'];
                $cell    = $entry['cell'];
                $norm    = $this->normalizeCode($rawCode);

                if (! isset($samplesByNormalizedCode[$norm])) {
                    $foreignSamples[] = [
                        'code'        => $rawCode,
                        'sack_number' => $sackNum,
                        'cell'        => $cell,
                    ];
                    continue;
                }

                $occurrencesByNorm[$norm][] = [
                    'code'        => $rawCode,
                    'sack_number' => $sackNum,
                    'cell'        => $cell,
                ];

                // En la primera aparición se registra para advertencias de peso e inserción
                if (count($occurrencesByNorm[$norm]) === 1) {
                    $sample                        = $samplesByNormalizedCode[$norm];
                    $matchedSampleIds[$sample->id] = true;

                    $rowsToInsert[] = [
                        'work_order_id'        => $workOrder->id,
                        'drill_hole_sample_id' => $sample->id,
                        'sack_number'          => $sackNum,
                        'position'             => $posIdx + 1,
                    ];
                }
            }
        }

        $duplicateSamples = [];
        foreach ($occurrencesByNorm as $occurrences) {
            if (count($occurrences) > 1) {
                $duplicateSamples[] = [
                    'code'        => $occurrences[0]['code'],
                    'occurrences' => $occurrences,
                ];
            }
        }

        $missingSamples = $woSamples
            ->filter(fn ($s) => ! isset($matchedSampleIds[$s->id]))
            ->pluck('sample_number')
            ->values()
            ->all();

        // 4. Advertencias de sobrepeso (no bloqueantes, calculadas incluso si hubo otros errores)
        $warnings = $this->detectOverweightWarnings($woSamples, $rowsToInsert);

        $errors = [
            'duplicate_headers'   => $duplicateHeaders,
            'discontinuous_sacks' => $discontinuousSacks,
            'foreign_samples'     => $foreignSamples,
            'duplicate_samples'   => $duplicateSamples,
            'missing_samples'     => $missingSamples,
        ];

        $errorCount = count($duplicateHeaders)
            + count($discontinuousSacks)
            + count($foreignSamples)
            + count($duplicateSamples)
            + count($missingSamples);

        $summary = [
            'total_sacks'            => count($parsedSacks),
            'total_samples_found'    => $totalSamplesFound,
            'total_samples_matched'  => count($matchedSampleIds),
            'total_samples_expected' => $woSamples->count(),
            'error_count'            => $errorCount,
            'warning_count'          => count($warnings),
        ];

        $isValid         = ($errorCount === 0);
        $plainTextReport = $this->buildPlainTextReport(
            $workOrder,
            $excelWoCode,
            $summary,
            $errors,
            $warnings,
            null
        );

        return [
            'is_valid'          => $isValid,
            'fatal_error'       => null,
            'excel_wo_code'     => $excelWoCode,
            'summary'           => $summary,
            'errors'            => $errors,
            'warnings'          => $warnings,
            'plain_text_report' => $plainTextReport,
            'rows_to_insert'    => $rowsToInsert,
        ];
    }

    /**
     * Remueve datos internos de inserción para serializar de forma ligera en Livewire.
     *
     * @param  array<string, mixed>  $analysis
     * @return array<string, mixed>
     */
    public function extractLivewireSafeReport(array $analysis): array
    {
        unset($analysis['rows_to_insert']);

        return $analysis;
    }

    /**
     * Resuelve la ruta absoluta local de un archivo subido en Filament FileUpload (estado reactivo o guardado).
     */
    public function resolveUploadedFilePath(mixed $state): ?string
    {
        if (empty($state)) {
            return null;
        }

        $file = $state;
        if (is_array($state)) {
            $uploaded = array_filter(
                $state,
                static fn ($item): bool => $item instanceof SymfonyFile
            );
            $file = ! empty($uploaded) ? end($uploaded) : end($state);
        }

        if ($file instanceof SymfonyFile) {
            $realPath = $file->getRealPath();
            if (is_string($realPath) && $realPath !== '' && file_exists($realPath)) {
                return $realPath;
            }

            $pathName = $file->getPathname();

            return is_string($pathName) && $pathName !== '' && file_exists($pathName) ? $pathName : null;
        }

        if (is_string($file) && trim($file) !== '') {
            if (Storage::disk('local')->exists($file)) {
                return Storage::disk('local')->path($file);
            }

            if (file_exists($file)) {
                return $file;
            }
        }

        return null;
    }

    /**
     * Lee el Excel del formato de costales, valida Work Order y pertenencia/completitud
     * de muestras, persiste el acomodo real en BD y retorna resumen + advertencias de peso.
     *
     * @return array{total_sacks: int, total_samples: int, warnings: array<int, string>}
     *
     * @throws DomainException si falla alguna validación bloqueante o de permisos
     */
    public function importFromExcel(WorkOrder $workOrder, string $filePath, ?User $user = null): array
    {
        $analysis = $this->analyzeExcel($workOrder, $filePath, $user);

        if ($analysis['fatal_error'] !== null) {
            throw new DomainException($analysis['fatal_error']);
        }

        if (! $analysis['is_valid']) {
            throw new DomainException($this->buildConsolidatedErrorMessage($workOrder, $analysis['errors']));
        }

        $rowsToInsert = $analysis['rows_to_insert'];
        $warnings     = $analysis['warnings'];
        $totalSacks   = $analysis['summary']['total_sacks'];
        $totalSamples = $analysis['summary']['total_samples_matched'];

        $now    = now();
        $userId = $user?->id ?? auth()->id();

        $insertBatch = array_map(static function (array $row) use ($userId, $now): array {
            return $row + [
                'imported_by' => $userId,
                'created_at'  => $now,
                'updated_at'  => $now,
            ];
        }, $rowsToInsert);

        DB::transaction(function () use ($workOrder, $insertBatch): void {
            WorkOrderSackItem::where('work_order_id', $workOrder->id)->delete();

            foreach (array_chunk($insertBatch, 500) as $chunk) {
                WorkOrderSackItem::insert($chunk);
            }
        });

        activity('sack_layout')
            ->performedOn($workOrder)
            ->causedBy($user ?? auth()->user())
            ->withProperties([
                'work_order_code' => $workOrder->work_order_code,
                'total_sacks'     => $totalSacks,
                'total_samples'   => $totalSamples,
                'warnings'        => $warnings,
            ])
            ->log('Acomodo real de costales importado desde Excel');

        return [
            'total_sacks'   => $totalSacks,
            'total_samples' => $totalSamples,
            'warnings'      => $warnings,
        ];
    }

    /**
     * Elimina el acomodo importado manualmente para volver al cálculo automático.
     *
     * @throws DomainException si el usuario no tiene permisos para modificar el acomodo
     */
    public function resetLayout(WorkOrder $workOrder, ?User $user = null): int
    {
        $lockReason = $workOrder->getSackLayoutLockReason($user);
        if ($lockReason !== null) {
            throw new DomainException($lockReason);
        }

        $deleted = WorkOrderSackItem::where('work_order_id', $workOrder->id)->delete();

        if ($deleted > 0) {
            activity('sack_layout')
                ->performedOn($workOrder)
                ->causedBy($user ?? auth()->user())
                ->withProperties([
                    'work_order_code' => $workOrder->work_order_code,
                    'deleted_items'   => $deleted,
                ])
                ->log('Acomodo de costales restablecido a cálculo automático');
        }

        return $deleted;
    }

    /**
     * Construye el reporte estándar cuando ocurre un error fatal temprano.
     *
     * @return array<string, mixed>
     */
    private function buildFatalReport(
        WorkOrder $workOrder,
        string $fatalError,
        ?string $excelWoCode,
        int $expectedCount
    ): array {
        $summary = [
            'total_sacks'            => 0,
            'total_samples_found'    => 0,
            'total_samples_matched'  => 0,
            'total_samples_expected' => $expectedCount,
            'error_count'            => 1,
            'warning_count'          => 0,
        ];

        $errors = [
            'duplicate_headers'   => [],
            'discontinuous_sacks' => [],
            'foreign_samples'     => [],
            'duplicate_samples'   => [],
            'missing_samples'     => [],
        ];

        return [
            'is_valid'          => false,
            'fatal_error'       => $fatalError,
            'excel_wo_code'     => $excelWoCode,
            'summary'           => $summary,
            'errors'            => $errors,
            'warnings'          => [],
            'plain_text_report' => $this->buildPlainTextReport(
                $workOrder,
                $excelWoCode,
                $summary,
                $errors,
                [],
                $fatalError
            ),
            'rows_to_insert'    => [],
        ];
    }

    /**
     * Escanea dinámicamente todos los bloques "COSTAL X" capturando folios y coordenadas exactas de celda.
     * Ignora columnas de costales vacías al final y reporta huecos o encabezados repetidos sin abortar.
     *
     * @return array{
     *     fatal_error: ?string,
     *     sacks: array<int, array<int, array{code: string, cell: string}>>,
     *     duplicate_headers: array<int, array{sack_number: int, rows: array<int, int>}>,
     *     discontinuous_sacks: array<int, array{sack_number: int, message: string}>
     * }
     */
    private function parseSacksDetailedFromSheet(Worksheet $sheet): array
    {
        $highestRow      = $sheet->getHighestRow();
        $highestColIndex = min(Coordinate::columnIndexFromString($sheet->getHighestColumn()), 26);

        $headerBlocks = [];
        $stopRow      = $highestRow + 1;

        for ($row = 10; $row <= $highestRow; $row++) {
            $colAText = strtoupper($this->readCellString($sheet, "A{$row}"));
            $colCText = strtoupper($this->readCellString($sheet, "C{$row}"));
            if (
                str_starts_with($colAText, 'OBSERVACIONES')
                || str_starts_with($colAText, 'FIRMAS DE AUTORIZ')
                || ($colAText === 'ENVIADO POR' && $colCText === 'RECIBIDO POR')
            ) {
                $stopRow = $row;
                break;
            }

            $columnsInRow = [];
            for ($colIdx = 1; $colIdx <= $highestColIndex; $colIdx++) {
                $colLetter = Coordinate::stringFromColumnIndex($colIdx);
                $cellVal   = $this->readCellString($sheet, "{$colLetter}{$row}");

                if (preg_match('/^COSTAL\s*#?\s*(\d+)$/iu', $cellVal, $matches)) {
                    $columnsInRow[$colLetter] = (int) $matches[1];
                }
            }

            if (! empty($columnsInRow)) {
                $headerBlocks[] = [
                    'row'     => $row,
                    'columns' => $columnsInRow,
                ];
            }
        }

        if (empty($headerBlocks)) {
            return [
                'fatal_error'         => 'No se encontraron bloques de encabezados "COSTAL X" en el archivo Excel.',
                'sacks'               => [],
                'duplicate_headers'   => [],
                'discontinuous_sacks' => [],
            ];
        }

        $parsedSacks      = [];
        $headerRowsBySack = [];

        foreach ($headerBlocks as $bIdx => $block) {
            $startDataRow = $block['row'] + 1;
            $endDataRow   = isset($headerBlocks[$bIdx + 1])
                ? ($headerBlocks[$bIdx + 1]['row'] - 1)
                : ($stopRow - 1);

            if ($endDataRow < $startDataRow) {
                continue;
            }

            foreach ($block['columns'] as $colLetter => $sackNum) {
                $entries = [];
                for ($r = $startDataRow; $r <= $endDataRow; $r++) {
                    $val = $this->readCellString($sheet, "{$colLetter}{$r}");
                    if ($val !== '') {
                        $entries[] = [
                            'code' => $val,
                            'cell' => "{$colLetter}{$r}",
                        ];
                    }
                }

                if (! empty($entries)) {
                    $headerRowsBySack[$sackNum][] = $block['row'];
                    if (! isset($parsedSacks[$sackNum])) {
                        $parsedSacks[$sackNum] = $entries;
                    } else {
                        $parsedSacks[$sackNum] = array_merge($parsedSacks[$sackNum], $entries);
                    }
                }
            }
        }

        if (empty($parsedSacks)) {
            return [
                'fatal_error'         => 'Los costales de la plantilla están vacíos; no se encontraron muestras para importar.',
                'sacks'               => [],
                'duplicate_headers'   => [],
                'discontinuous_sacks' => [],
            ];
        }

        ksort($parsedSacks);

        $duplicateHeaders = [];
        foreach ($headerRowsBySack as $sackNum => $rows) {
            if (count($rows) > 1) {
                $duplicateHeaders[] = [
                    'sack_number' => (int) $sackNum,
                    'rows'        => array_values($rows),
                ];
            }
        }

        $discontinuousSacks = [];
        $maxNum             = max(array_keys($parsedSacks));
        for ($n = 1; $n <= $maxNum; $n++) {
            if (! isset($parsedSacks[$n])) {
                $discontinuousSacks[] = [
                    'sack_number' => $n,
                    'message'     => "COSTAL {$n} quedó vacío mientras existen costales posteriores.",
                ];
            }
        }

        return [
            'fatal_error'         => null,
            'sacks'               => $parsedSacks,
            'duplicate_headers'   => $duplicateHeaders,
            'discontinuous_sacks' => $discontinuousSacks,
        ];
    }

    /**
     * Genera un mensaje consolidado con todas las categorías de error para DomainException.
     *
     * @param  array<string, mixed>  $errors
     */
    private function buildConsolidatedErrorMessage(WorkOrder $workOrder, array $errors): string
    {
        $parts = [];

        if (! empty($errors['duplicate_headers'])) {
            $labels = array_map(
                fn (array $h): string => "COSTAL {$h['sack_number']} (filas " . implode(', ', $h['rows']) . ')',
                $errors['duplicate_headers']
            );
            $parts[] = 'Encabezados duplicados: ' . implode(', ', $labels) . '.';
        }

        if (! empty($errors['discontinuous_sacks'])) {
            $labels = array_map(
                fn (array $d): string => "COSTAL {$d['sack_number']}",
                $errors['discontinuous_sacks']
            );
            $parts[] = 'Numeración de costales discontinua: quedaron vacíos o faltan ' . implode(', ', $labels) . '.';
        }

        if (! empty($errors['foreign_samples'])) {
            $total       = count($errors['foreign_samples']);
            $previewList = implode(', ', array_map(
                fn (array $f): string => "{$f['code']} (COSTAL {$f['sack_number']} · {$f['cell']})",
                array_slice($errors['foreign_samples'], 0, 10)
            )) . ($total > 10 ? '...' : '');

            $parts[] = "El archivo contiene {$total} muestra(s) que NO pertenecen a la Work Order {$workOrder->work_order_code}: {$previewList}.";
        }

        if (! empty($errors['duplicate_samples'])) {
            $total       = count($errors['duplicate_samples']);
            $previewList = implode(', ', array_map(function (array $d): string {
                $locs = implode(' y ', array_map(
                    fn (array $o): string => "COSTAL {$o['sack_number']} ({$o['cell']})",
                    $d['occurrences']
                ));

                return "{$d['code']} ({$locs})";
            }, array_slice($errors['duplicate_samples'], 0, 8))) . ($total > 8 ? '...' : '');

            $parts[] = "Se detectaron muestras duplicadas en el archivo: {$previewList}.";
        }

        if (! empty($errors['missing_samples'])) {
            $total       = count($errors['missing_samples']);
            $previewList = implode(', ', array_slice($errors['missing_samples'], 0, 10))
                . ($total > 10 ? '...' : '');

            $parts[] = "Faltan {$total} muestra(s) de la Work Order {$workOrder->work_order_code} en la plantilla: {$previewList}.";
        }

        return implode("\n", $parts);
    }

    /**
     * Construye el resumen en texto plano listo para copiar al portapapeles.
     *
     * @param  array<string, int>  $summary
     * @param  array<string, mixed>  $errors
     * @param  array<int, string>  $warnings
     */
    private function buildPlainTextReport(
        WorkOrder $workOrder,
        ?string $excelWoCode,
        array $summary,
        array $errors,
        array $warnings,
        ?string $fatalError
    ): string {
        $lines = [
            "DIAGNÓSTICO DE IMPORTACIÓN DE COSTALES — WO {$workOrder->work_order_code}",
            str_repeat('-', 56),
        ];

        if ($excelWoCode !== null && $excelWoCode !== '') {
            $lines[] = "WO detectada en Excel: {$excelWoCode}";
        }

        if ($fatalError !== null) {
            $lines[] = "ERROR CRÍTICO: {$fatalError}";

            return implode("\n", $lines);
        }

        $lines[] = "Costales detectados: {$summary['total_sacks']} | Muestras válidas: {$summary['total_samples_matched']}/{$summary['total_samples_expected']} | Errores: {$summary['error_count']} | Advertencias: {$summary['warning_count']}";

        if (! empty($errors['duplicate_headers'])) {
            $lines[] = '';
            $lines[] = '[Encabezados duplicados]';
            foreach ($errors['duplicate_headers'] as $item) {
                $lines[] = "- COSTAL {$item['sack_number']} repetido en filas: " . implode(', ', $item['rows']);
            }
        }

        if (! empty($errors['discontinuous_sacks'])) {
            $lines[] = '';
            $lines[] = '[Numeración discontinua / costales vacíos intermedios]';
            foreach ($errors['discontinuous_sacks'] as $item) {
                $lines[] = "- {$item['message']}";
            }
        }

        if (! empty($errors['foreign_samples'])) {
            $lines[] = '';
            $lines[] = '[Muestras que NO pertenecen a esta Work Order]';
            foreach ($errors['foreign_samples'] as $item) {
                $lines[] = "- {$item['code']} -> COSTAL {$item['sack_number']} (celda {$item['cell']})";
            }
        }

        if (! empty($errors['duplicate_samples'])) {
            $lines[] = '';
            $lines[] = '[Muestras duplicadas en el archivo]';
            foreach ($errors['duplicate_samples'] as $item) {
                $locs    = implode(', ', array_map(
                    fn (array $o): string => "COSTAL {$o['sack_number']} ({$o['cell']})",
                    $item['occurrences']
                ));
                $lines[] = "- {$item['code']} -> {$locs}";
            }
        }

        if (! empty($errors['missing_samples'])) {
            $lines[] = '';
            $lines[] = '[Muestras faltantes de la Work Order]';
            $lines[] = '- ' . implode(', ', $errors['missing_samples']);
        }

        if (! empty($warnings)) {
            $lines[] = '';
            $lines[] = '[Advertencias de peso (no bloqueantes)]';
            foreach ($warnings as $w) {
                $lines[] = "- {$w}";
            }
        }

        return implode("\n", $lines);
    }

    /**
     * Extrae el código de Work Order de la celda E2 (con respaldo buscando la etiqueta "WORK ORDER").
     */
    private function extractWorkOrderCode(Worksheet $sheet): string
    {
        $e2 = $this->readCellString($sheet, 'E2');
        if ($e2 !== '') {
            return $e2;
        }

        for ($r = 1; $r <= 5; $r++) {
            for ($c = 1; $c <= 8; $c++) {
                $col = Coordinate::stringFromColumnIndex($c);
                $val = strtoupper($this->readCellString($sheet, "{$col}{$r}"));
                if ($val === 'WORK ORDER') {
                    $below = $this->readCellString($sheet, $col . ($r + 1));
                    if ($below !== '') {
                        return $below;
                    }
                    $rightCol = Coordinate::stringFromColumnIndex($c + 1);
                    $right    = $this->readCellString($sheet, "{$rightCol}{$r}");
                    if ($right !== '') {
                        return $right;
                    }
                }
            }
        }

        return '';
    }

    /**
     * Detecta costales cuyo peso supera el máximo configurado (solo advertencia, no bloqueante).
     *
     * @param  iterable<DrillHoleSample>  $woSamples
     * @param  array<int, array<string, mixed>>  $rowsToInsert
     * @return array<int, string>
     */
    private function detectOverweightWarnings(iterable $woSamples, array $rowsToInsert): array
    {
        $settings      = SampleSetting::getSettings();
        $maxWeight     = (float) ($settings->max_sack_weight ?? 25.0);
        $defaultWeight = (float) config('coreflow.default_sample_weight', 1.0);
        $samplesById   = collect($woSamples)->keyBy('id');

        $sackWeights = [];
        foreach ($rowsToInsert as $row) {
            $sackNum = (int) $row['sack_number'];
            $sample  = $samplesById->get($row['drill_hole_sample_id']);
            if (! $sample) {
                continue;
            }
            $sackWeights[$sackNum] = round(
                ($sackWeights[$sackNum] ?? 0.0) + $this->sackFormGeneratorService->resolveSampleWeight($sample, $settings, $defaultWeight),
                3
            );
        }

        $warnings = [];
        foreach ($sackWeights as $sackNum => $weight) {
            if ($weight > ($maxWeight + 0.0001)) {
                $warnings[] = sprintf(
                    'COSTAL %d: %.2f kg (supera el límite de %.2f kg)',
                    $sackNum,
                    $weight,
                    $maxWeight
                );
            }
        }

        return $warnings;
    }

    private function readCellString(Worksheet $sheet, string $coordinate): string
    {
        $cell      = $sheet->getCell($coordinate);
        $formatted = trim((string) $cell->getFormattedValue());

        if ($formatted !== '') {
            return $formatted;
        }

        return trim((string) $cell->getCalculatedValue());
    }

    private function normalizeCode(string $value): string
    {
        return strtoupper((string) preg_replace('/\s+/', ' ', trim($value)));
    }
}

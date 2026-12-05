<?php

namespace App\Services;

use App\Models\DrillHoleSample;
use App\Models\SampleSetting;
use App\Models\User;
use App\Models\WorkOrder;
use App\Models\WorkOrderSackItem;
use Illuminate\Support\Carbon;
use Exception;
use Illuminate\Support\Facades\Log;
use RuntimeException;

use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SackFormGeneratorService
{
    /**
     * Prepara todos los datos de cabecera, costales y saltos de serie para una Work Order.
     *
     * @return array{
     *     workOrder: WorkOrder,
     *     samples: \Illuminate\Database\Eloquent\Collection,
     *     proyectoNombre: string,
     *     sentFrom: string,
     *     geologo: string,
     *     sentDate: string,
     *     totalSamples: int,
     *     sacks: array<int, array{number: int, weight: float, samples: array<string>}>,
     *     totalSacks: int,
     *     seriesStarts: array<string, bool>
     * }
     */
    public function prepareData(WorkOrder $workOrder): array
    {
        // 1. Cargar las muestras asociadas ordenadas por número de muestra
        $samples = DrillHoleSample::where('work_order_id', $workOrder->id)
            ->with(['proyecto', 'barreno.proyecto', 'duplicateSample', 'geologist'])
            ->orderByRaw('CAST(sample_number AS UNSIGNED), sample_number')
            ->get();

        if ($samples->isEmpty()) {
            throw new RuntimeException('La Work Order no tiene muestras asignadas.');
        }

        // 2. Obtener datos de cabecera
        $proyectoNombre = $this->resolveProjectName($samples);
        $sentFrom       = $this->resolveSentFrom($workOrder, $samples);
        $geologo        = $this->resolveGeologistName($samples);
        $sentDate       = $this->resolveSentDate($workOrder, $samples);

        $totalSamples = $samples->count();

        // 3. Agrupar muestras en sacos (costales): usar acomodo real importado si existe y está sincronizado,
        // o calcular automáticamente aplicando las reglas configuradas en Samples Settings
        $settings      = SampleSetting::getSettings();
        $maxWeight     = (float) ($settings->max_sack_weight ?? 25.0);
        $defaultWeight = (float) config('coreflow.default_sample_weight', 1.0);

        $storedItems = WorkOrderSackItem::with('importer')
            ->where('work_order_id', $workOrder->id)
            ->orderBy('sack_number')
            ->orderBy('position')
            ->get();

        $layoutSource   = 'automatic';
        $importedByName = null;
        $importedAt     = null;
        $hasStaleImport = false;

        if ($storedItems->isNotEmpty()) {
            $storedSampleIds  = $storedItems->pluck('drill_hole_sample_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
            $currentSampleIds = $samples->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();

            if ($storedSampleIds === $currentSampleIds) {
                $samplesById    = $samples->keyBy('id');
                $sacks          = [];
                $orderedSamples = [];

                foreach ($storedItems->groupBy('sack_number') as $sackNum => $group) {
                    $codes      = [];
                    $sackWeight = 0.0;

                    foreach ($group as $item) {
                        $s = $samplesById->get($item->drill_hole_sample_id);
                        if (! $s) {
                            continue;
                        }
                        $codes[]          = $s->sample_number;
                        $sackWeight       = round($sackWeight + $this->resolveSampleWeight($s, $settings, $defaultWeight), 3);
                        $orderedSamples[] = $s;
                    }

                    if (! empty($codes)) {
                        $sacks[] = [
                            'number'  => (int) $sackNum,
                            'weight'  => $sackWeight,
                            'samples' => $codes,
                        ];
                    }
                }

                $totalSacks     = count($sacks);
                $seriesStarts   = $this->detectSeriesStarts($orderedSamples);
                $layoutSource   = 'imported';
                $firstItem      = $storedItems->first();
                $importedByName = $firstItem?->importer?->name ?? 'Usuario';
                $importedAt     = $firstItem?->created_at?->format('d/m/Y H:i');
            } else {
                $hasStaleImport = true;
                $sacks          = $this->buildSacks($samples, $maxWeight, $defaultWeight, $settings);
                $totalSacks     = count($sacks);
                $seriesStarts   = $this->detectSeriesStarts($samples);
            }
        } else {
            $sacks        = $this->buildSacks($samples, $maxWeight, $defaultWeight, $settings);
            $totalSacks   = count($sacks);
            $seriesStarts = $this->detectSeriesStarts($samples);
        }

        return compact(
            'workOrder',
            'samples',
            'proyectoNombre',
            'sentFrom',
            'geologo',
            'sentDate',
            'totalSamples',
            'sacks',
            'totalSacks',
            'seriesStarts',
            'layoutSource',
            'importedByName',
            'importedAt',
            'hasStaleImport'
        );
    }

    /**
     * Prepara los datos enriquecidos para la vista previa visual del acomodo de costales.
     * Reutiliza exactamente el mismo empaque y orden de prepareData() (paridad 1:1 con PDF y Excel),
     * agregando metadatos solo visuales: peso vs límite, CoreSize + metraje y tipo de control QC.
     *
     * @return array<string, mixed>
     */
    public function preparePreviewData(WorkOrder $workOrder): array
    {
        $data = $this->prepareData($workOrder);
        $data['samples']->loadMissing('standardSample');

        $settings      = SampleSetting::getSettings();
        $maxWeight     = (float) ($settings->max_sack_weight ?? 25.0);
        $defaultWeight = (float) config('coreflow.default_sample_weight', 1.0);

        $samplesQueue = [];
        foreach ($data['samples'] as $sample) {
            $samplesQueue[(string) $sample->sample_number][] = $sample;
        }

        $previewSacks         = [];
        $overweightSacks      = [];
        $totalWeight          = 0.0;
        $blankCount           = 0;
        $standardCount        = 0;
        $duplicateCount       = 0;
        $originalCount        = 0;
        $estimatedWeightCount = 0;

        foreach ($data['sacks'] as $sack) {
            $items              = [];
            $sackMeters         = 0.0;
            $sackCoreSize       = null;
            $hasEstimatedWeight = false;

            foreach ($sack['samples'] as $sampleCode) {
                $codeKey = (string) $sampleCode;
                $sample  = !empty($samplesQueue[$codeKey]) ? array_shift($samplesQueue[$codeKey]) : null;

                $explicitCore = $sample ? $this->resolveExplicitCoreSize($sample) : null;
                if ($sackCoreSize === null && $explicitCore !== null) {
                    $sackCoreSize = $explicitCore;
                }

                $meters     = $sample ? $this->resolveSampleLength($sample) : 0.0;
                $sackMeters = round($sackMeters + $meters, 2);

                $sampleWeight = $sample ? $this->resolveSampleWeight($sample, $settings, $defaultWeight) : 0.0;
                $isEstimated  = $sample ? (empty($sample->weight) || (float) $sample->weight <= 0) : true;
                if ($isEstimated) {
                    $hasEstimatedWeight = true;
                    $estimatedWeightCount++;
                }

                $control = $sample
                    ? $this->resolveControlMeta($sample)
                    : ['type' => null, 'label' => null, 'short' => null, 'detail' => null];

                match ($control['type']) {
                    'BLANK'     => $blankCount++,
                    'STANDARD'  => $standardCount++,
                    'DUPLICATE' => $duplicateCount++,
                    default     => $originalCount++,
                };

                $items[] = [
                    'sample_number'       => $sampleCode,
                    'is_series_start'     => !empty($data['seriesStarts'][$sampleCode]),
                    'control_type'        => $control['type'],
                    'control_label'       => $control['label'],
                    'control_short'       => $control['short'],
                    'control_detail'      => $control['detail'],
                    'core_size'           => $explicitCore,
                    'meters'              => round($meters, 2),
                    'weight'              => round($sampleWeight, 3),
                    'is_estimated_weight' => $isEstimated,
                ];
            }

            $sackWeight   = round((float) $sack['weight'], 2);
            $totalWeight  = round($totalWeight + (float) $sack['weight'], 2);
            $rawWeightPct = $maxWeight > 0 ? round(((float) $sack['weight'] / $maxWeight) * 100, 1) : 0.0;
            $weightPct    = min(100.0, $rawWeightPct);
            $isOverweight = ((float) $sack['weight']) > ($maxWeight + 0.0001);

            if ($isOverweight) {
                $overweightSacks[] = [
                    'number' => $sack['number'],
                    'weight' => $sackWeight,
                ];
            }

            $previewSacks[] = [
                'number'               => $sack['number'],
                'weight'               => $sackWeight,
                'max_weight'           => round($maxWeight, 2),
                'weight_pct'           => $weightPct,
                'raw_weight_pct'       => $rawWeightPct,
                'is_overweight'        => $isOverweight,
                'core_size'            => $sackCoreSize,
                'total_meters'         => round($sackMeters, 2),
                'max_meters'           => $this->coreSizeMaxMeters($sackCoreSize),
                'sample_count'         => count($items),
                'has_estimated_weight' => $hasEstimatedWeight,
                'items'                => $items,
            ];
        }

        return $data + [
            'previewSacks'    => $previewSacks,
            'overweightSacks' => $overweightSacks,
            'maxWeight'       => round($maxWeight, 2),
            'totalWeight'     => round($totalWeight, 2),
            'summary'      => [
                'originals'         => $originalCount,
                'blanks'            => $blankCount,
                'standards'         => $standardCount,
                'duplicates'        => $duplicateCount,
                'estimated_weights' => $estimatedWeightCount,
            ],
        ];
    }

    /**
     * Límite referencial de metraje por costal según diámetro de núcleo.
     */
    private function coreSizeMaxMeters(?string $coreSize): ?float
    {
        return match ($coreSize) {
            'PQ'    => 4.0,
            'HQ'    => 6.0,
            'NQ'    => 10.0,
            'BQ'    => 12.0,
            default => null,
        };
    }

    /**
     * Resuelve la etiqueta visual de control QA/QC para la vista previa de costales.
     *
     * @return array{type: ?string, label: ?string, short: ?string, detail: ?string}
     */
    private function resolveControlMeta(DrillHoleSample $sample): array
    {
        if ($sample->isBlank()) {
            return [
                'type'   => 'BLANK',
                'label'  => 'Blanco',
                'short'  => 'BLK',
                'detail' => trim((string) ($sample->control_type ?: 'Blanco')),
            ];
        }

        if ($sample->isStandard()) {
            return [
                'type'   => 'STANDARD',
                'label'  => 'Estándar',
                'short'  => 'STD',
                'detail' => trim((string) ($sample->standardSample?->standard_name ?: $sample->control_type ?: 'Estándar')),
            ];
        }

        if ($sample->isDuplicate()) {
            return [
                'type'   => 'DUPLICATE',
                'label'  => 'Duplicado',
                'short'  => 'DUP',
                'detail' => trim((string) ($sample->control_type ?: 'Duplicado')),
            ];
        }

        return [
            'type'   => null,
            'label'  => null,
            'short'  => null,
            'detail' => null,
        ];
    }

    /**
     * Genera y retorna el binario PDF del Registro de Costales para integrarlo en el expediente unificado.
     */
    public function generatePdfBinary(WorkOrder $workOrder): string
    {
        $data = $this->prepareData($workOrder);

        $pdf = Pdf::loadView('pdf.sacks-form', $data)
            ->setPaper('letter', 'portrait')
            ->setOption('isHtml5ParserEnabled', true)
            ->setOption('isRemoteEnabled', false)
            ->setOption('defaultFont', 'Helvetica');

        return $pdf->output();
    }

    /**
     * Genera y retorna una respuesta de descarga en formato Excel (.xlsx)
     * del Registro de Costales para la Work Order proporcionada.
     */
    public function generate(WorkOrder $workOrder, ?string $customTemplatePath = null): StreamedResponse
    {
        // 1. Preparar datos y validar existencia de muestras
        $data = $this->prepareData($workOrder);

        // 2. Cargar la plantilla Excel
        $templatePath = $this->resolveTemplatePath($customTemplatePath);

        if ($templatePath === null) {
            $searchedPaths = $customTemplatePath !== null
                ? [$customTemplatePath]
                : [
                    resource_path('templates/formatoCostalTemplate.xlsx'),
                    storage_path('app/templates/formatoCostalTemplate.xlsx'),
                ];

            Log::error('Plantilla de costales no encontrada.', [
                'work_order_id'   => $workOrder->id,
                'work_order_code' => $workOrder->work_order_code,
                'searched_paths'  => $searchedPaths,
            ]);

            throw new RuntimeException(
                'No se encontró la plantilla de costales (formatoCostalTemplate.xlsx) en el servidor.'
            );
        }

        $spreadsheet = IOFactory::load($templatePath);
        $sheet = $spreadsheet->getActiveSheet();

        // 3. Llenar encabezados generales según las posiciones exactas del formato
        $sheet->setCellValue('E2', $workOrder->work_order_code);

        // Columna B (Merged B:C)
        $sheet->setCellValue('B7', 'Drill Core');
        $sheet->setCellValue('B8', (string) $data['totalSamples']);
        $sheet->setCellValue('B9', (string) $data['totalSacks']);
        $sheet->setCellValue('B10', 'ALS');
        $sheet->setCellValue('B11', $data['sentDate']);

        // Columna E (Fila 7-11)
        $sheet->setCellValue('E7', $data['proyectoNombre']);
        $sheet->setCellValue('E8', $data['sentFrom']);
        $sheet->setCellValue('E9', $data['geologo']);
        $sheet->setCellValue('E10', ''); // Vehículo en blanco
        $sheet->setCellValue('E11', ''); // Conductor en blanco

        // 4. Escribir los costales y sus muestras aplicando los colores y alturas de fila legibles (20pt)
        $this->populateSacksGrid($sheet, $data['sacks'], $data['seriesStarts']);

        // 4.1 Fecha en "Firmas de Autorización" (igual a la fecha de envío en B11)
        $this->writePrintDate($sheet, $data['sentDate']);

        // 5. Preparar la descarga StreamedResponse compatible con Filament/Livewire
        $filename = "Registro_Costales_WO_{$workOrder->work_order_code}.xlsx";

        return response()->streamDownload(
            function () use ($spreadsheet) {
                $writer = IOFactory::createWriter($spreadsheet, 'Xlsx');
                $writer->save('php://output');
            },
            $filename,
            [
                'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'Cache-Control' => 'max-age=0',
            ]
        );
    }

    /**
     * Nombres únicos de proyecto tomados del barreno de las muestras (fuente real del proyecto).
     *
     * @return array<int, string>
     */
    private function barrenoProjectNames($samples): array
    {
        return collect($samples)
            ->map(fn ($s) => $s->barreno?->proyecto?->nombre)
            ->filter()
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Proyecto (E7): proyecto del barreno; si no existe, el de la muestra; si no, 'Media Luna'.
     */
    private function resolveProjectName($samples): string
    {
        $names = $this->barrenoProjectNames($samples);

        if (!empty($names)) {
            return implode(', ', $names);
        }

        return collect($samples)->map(fn ($s) => $s->proyecto?->nombre)->filter()->first() ?? 'Media Luna';
    }

    /**
     * Enviado desde (E8): Coreshack seleccionado en el Monitor (San Miguel / Nuevo Balsas).
     * Si no se ha capturado, hace fallback al proyecto del barreno o de la muestra.
     */
    public function resolveSentFrom(WorkOrder $workOrder, $samples): string
    {
        if (!empty($workOrder->coreshack)) {
            return $workOrder->coreshack;
        }

        $sampleCoreshack = collect($samples)->whereNotNull('coreshack')->first()?->coreshack;
        if (!empty($sampleCoreshack)) {
            return $sampleCoreshack;
        }

        return $this->resolveSentFromProject($samples);
    }

    /**
     * Enviado desde (E8): proyecto real donde está declarado el barreno.
     */
    private function resolveSentFromProject($samples): string
    {
        $names = $this->barrenoProjectNames($samples);

        if (!empty($names)) {
            return implode(', ', $names);
        }

        return collect($samples)->map(fn ($s) => $s->proyecto?->nombre)->filter()->first() ?? 'N/A';
    }

    /**
     * Geólogo (E9): Nombre del geólogo responsable capturado en las muestras de la Work Order.
     * Si no se capturó (registros históricos o sin geólogo), se retorna 'No Capturado'.
     */
    private function resolveGeologistName($samples): string
    {
        $firstWithGeologist = collect($samples)->first(fn ($s) => !empty($s->geologist_id));

        if ($firstWithGeologist && $firstWithGeologist->geologist && !empty($firstWithGeologist->geologist->name)) {
            return $firstWithGeologist->geologist->name;
        }

        return 'No Capturado';
    }

    /**
     * Fecha de Envío (B11): la capturada en el Monitor de Muestreo en formato DD/MM/AAAA.
     * Si no se ha capturado, retorna vacío para permitir captura manual en físico.
     */
    public function resolveSentDate(WorkOrder $workOrder, $samples): string
    {
        $date = collect($samples)->whereNotNull('sent_date')->first()?->sent_date
            ?? $workOrder->dispatch_date;

        return $date ? Carbon::parse($date)->format('d/m/Y') : '';
    }

    /**
     * Escribe la fecha en la celda de fecha de "Firmas de Autorización" (E51).
     * Si no se proporciona fecha ($authorizationDate === null o ''), se deja en blanco
     * para permitir firma y fecha manuscrita física.
     * Localiza dinámicamente la fila: columna E con el rótulo "FECHA"; la celda de captura queda debajo.
     */
    public function writePrintDate($sheet, ?string $authorizationDate = null): void
    {
        if (empty($authorizationDate)) {
            return;
        }

        $highest = $sheet->getHighestRow();
        $labelRow = null;

        for ($row = $highest; $row >= 1; $row--) {
            if (strtoupper(trim((string) $sheet->getCell("E{$row}")->getValue())) === 'FECHA') {
                $labelRow = $row;
                break;
            }
        }

        if ($labelRow === null) {
            // Respaldo: el título "FIRMAS DE AUTORIZACIÓN" está 2 filas arriba de la celda de fecha
            for ($row = $highest; $row >= 1; $row--) {
                if (str_starts_with(strtoupper(trim((string) $sheet->getCell("A{$row}")->getValue())), 'FIRMAS DE AUTORIZ')) {
                    $labelRow = $row + 1;
                    break;
                }
            }
        }

        if ($labelRow !== null) {
            $sheet->setCellValue('E' . ($labelRow + 1), $authorizationDate);
        }
    }

    /**
     * Resuelve la ruta de la plantilla Excel de costales buscando en las ubicaciones soportadas.
     */
    public function resolveTemplatePath(?string $customPath = null): ?string
    {
        if ($customPath !== null) {
            if ($this->isPathReadable($customPath)) {
                $real = realpath($customPath);
                return $real ?: $customPath;
            }
            return null;
        }

        $candidates = [
            resource_path('templates/formatoCostalTemplate.xlsx'),
            storage_path('app/templates/formatoCostalTemplate.xlsx'),
        ];

        foreach ($candidates as $path) {
            if (is_string($path) && $this->isPathReadable($path)) {
                $real = realpath($path);
                return $real ?: $path;
            }
        }

        return null;
    }

    /**
     * Verifica si un archivo existe y es legible (con fallback a fopen para compatibilidad Windows/PHP).
     */
    private function isPathReadable(string $path): bool
    {
        if (!file_exists($path)) {
            return false;
        }

        if (is_readable($path)) {
            return true;
        }

        $fp = @fopen($path, 'rb');
        if ($fp !== false) {
            fclose($fp);
            return true;
        }

        return false;
    }

    /**
     * Agrupa las muestras en costales aplicando las reglas del cliente por diámetro y metraje:
     * - PQ: máx. 2 muestras (3 - 4 m)
     * - HQ: máx. 3 muestras (6 m)
     * - NQ: máx. 4 muestras (8 m)
     * - BQ: máx. 5 muestras (10 m)
     * - Límite global absoluto: máximo 10 muestras por costal
     * - Límite de seguridad laboral: suma de pesos <= $maxWeight (25.0 kg)
     * - Distribución homogénea: reparte equitativamente para evitar costales huérfanos (ej. 11 BQ -> 6 y 5).
     *
     * @param iterable<DrillHoleSample> $samples
     * @return array<int, array{number: int, weight: float, samples: array<string>}>
     */
    public function buildSacks($samples, float $maxWeight = 25.0, float $defaultWeight = 1.0, ?SampleSetting $settings = null): array
    {
        $settings = $settings ?? SampleSetting::getSettings();

        if (empty($samples)) {
            return [];
        }

        $sampleList = is_array($samples)
            ? array_values($samples)
            : (method_exists($samples, 'values') ? $samples->values()->all() : iterator_to_array($samples));

        if (empty($sampleList)) {
            return [];
        }

        // 1. Dividir las muestras en secciones contiguas por diámetro (core_size).
        // Los controles sin núcleo (Blancos y Estándares) heredan la sección activa
        // para no fragmentar el diámetro en costales individuales.
        $sections       = [];
        $currentSection = [];
        $currentDiam    = null;

        foreach ($sampleList as $sample) {
            $explicitDiam = $this->resolveExplicitCoreSize($sample);
            if ($explicitDiam !== null) {
                $currentDiam = $explicitDiam;
                break;
            }
        }
        $currentDiam ??= 'HQ';

        foreach ($sampleList as $sample) {
            $explicitDiam = $this->resolveExplicitCoreSize($sample);
            $diam         = $explicitDiam ?? $currentDiam;

            if ($diam === $currentDiam) {
                $currentSection[] = $sample;
            } else {
                if (!empty($currentSection)) {
                    $sections[] = [
                        'diameter' => $currentDiam,
                        'samples'  => $currentSection,
                    ];
                }
                $currentSection = [$sample];
                $currentDiam    = $diam;
            }
        }

        if (!empty($currentSection)) {
            $sections[] = [
                'diameter' => $currentDiam,
                'samples'  => $currentSection,
            ];
        }

        // 2. Empacar cada sección de forma homogénea y numerar consecutivamente
        $allSacks   = [];
        $sackNumber = 1;

        foreach ($sections as $section) {
            $sectionSacks = $this->partitionSectionHomogeneously(
                $section['samples'],
                $section['diameter'],
                $maxWeight,
                $defaultWeight,
                $settings
            );

            foreach ($sectionSacks as $sack) {
                $sack['number'] = $sackNumber++;
                $allSacks[]     = $sack;
            }
        }

        return $allSacks;
    }

    /**
     * Determina si la muestra es un control sin núcleo físico (Blanco o Estándar)
     * que no posee core_size propio ni consume el cupo de muestras de roca por costal.
     */
    private function isNonCoreControlSample($sample): bool
    {
        if ($sample instanceof DrillHoleSample) {
            return $sample->isIneligibleForCoreSize();
        }

        $ctrl = strtoupper(trim((string) ($sample->control_type ?? '')));
        if ($ctrl === '') {
            return false;
        }

        return str_contains($ctrl, 'BLANK')
            || str_contains($ctrl, 'BLK')
            || str_contains($ctrl, 'BLANCO')
            || $ctrl === 'BCO'
            || str_contains($ctrl, 'STAND')
            || str_starts_with($ctrl, 'STD-')
            || $ctrl === 'STD'
            || $ctrl === 'ESTANDAR'
            || $ctrl === 'ESTÁNDAR';
    }

    /**
     * Resuelve el diámetro explícito de la muestra (PQ, HQ, NQ, BQ) o null si no tiene
     * o si es una muestra de control sin núcleo (Blanco / Estándar).
     */
    private function resolveExplicitCoreSize($sample): ?string
    {
        if ($this->isNonCoreControlSample($sample)) {
            return null;
        }

        $coreSize = strtoupper(trim((string) ($sample->core_size ?: $sample->barreno?->core_size)));

        if (str_starts_with($coreSize, 'PQ')) {
            return 'PQ';
        }
        if (str_starts_with($coreSize, 'HQ')) {
            return 'HQ';
        }
        if (str_starts_with($coreSize, 'NQ')) {
            return 'NQ';
        }
        if (str_starts_with($coreSize, 'BQ')) {
            return 'BQ';
        }

        return null;
    }

    /**
     * Resuelve el diámetro normalizado de la muestra (PQ, HQ, NQ, BQ).
     */
    public function resolveCoreSize($sample): string
    {
        return $this->resolveExplicitCoreSize($sample) ?? 'HQ';
    }

    /**
     * Particiona una sección homogénea de muestras según diámetro, metraje y peso.
     * Los límites de cantidad por diámetro aplican a las muestras con núcleo; los blancos y estándares
     * se integran en los costales contiguos mientras no se exceda el peso máximo ni el tope global de 10 muestras.
     *
     * @param array<DrillHoleSample> $samples
     * @return array<int, array{number: int, weight: float, samples: array<string>}>
     */
    private function partitionSectionHomogeneously(
        array $samples,
        string $coreSize,
        float $maxWeight,
        float $defaultWeight,
        SampleSetting $settings
    ): array {
        $rules = match ($coreSize) {
            'PQ' => ['nominal' => 2, 'max_samples' => 2, 'max_meters' => 4.0],
            'HQ' => ['nominal' => 3, 'max_samples' => 3, 'max_meters' => 6.0],
            'NQ' => ['nominal' => 4, 'max_samples' => 5, 'max_meters' => 10.0],
            'BQ' => ['nominal' => 5, 'max_samples' => 6, 'max_meters' => 12.0],
            default => ['nominal' => 3, 'max_samples' => 3, 'max_meters' => 6.0],
        };

        $n = count($samples);
        if ($n === 0) {
            return [];
        }

        $nCore = count(array_filter($samples, fn ($s) => !$this->isNonCoreControlSample($s)));

        // Sección compuesta únicamente por muestras de control (Blancos/Estándares)
        if ($nCore === 0) {
            return $this->partitionControlOnlySection($samples, $maxWeight, $defaultWeight, $settings);
        }

        // Número inicial de costales: round(N_core / nominal) para permitir balanceo homogéneo (ej. 11 BQ -> 2 costales de 6 y 5)
        $k = max(1, (int) round($nCore / $rules['nominal']));

        $finalSacks = [];
        $valid = false;

        while (!$valid && $k <= $nCore) {
            $candidateSacks = [];
            $base           = intdiv($nCore, $k);
            $bigLeft        = $nCore % $k;
            $smallLeft      = $k - $bigLeft;
            $sampleIdx      = 0;
            $possible       = true;

            for ($s = 1; $s <= $k; $s++) {
                $isLastSack = ($s === $k);
                $packed     = null;

                if ($bigLeft > 0) {
                    $packed = $this->tryPackSack(
                        $samples,
                        $sampleIdx,
                        $base + 1,
                        $rules,
                        $maxWeight,
                        $defaultWeight,
                        $settings,
                        $isLastSack
                    );
                    if ($packed !== null) {
                        $bigLeft--;
                    }
                }

                if ($packed === null && $smallLeft > 0 && $base > 0) {
                    $packed = $this->tryPackSack(
                        $samples,
                        $sampleIdx,
                        $base,
                        $rules,
                        $maxWeight,
                        $defaultWeight,
                        $settings,
                        $isLastSack
                    );
                    if ($packed !== null) {
                        $smallLeft--;
                    }
                }

                if ($packed === null) {
                    $possible = false;
                    break;
                }

                $sampleIdx = $packed['nextIdx'];
                $candidateSacks[] = [
                    'number'  => $s,
                    'weight'  => $packed['weight'],
                    'samples' => $packed['samples'],
                ];
            }

            if ($possible && count($candidateSacks) === $k && $sampleIdx === $n) {
                $valid = true;
                $finalSacks = $candidateSacks;
            } else {
                $k++; // Incrementar y reintentar balanceo
            }
        }

        if (!$valid || empty($finalSacks)) {
            return $this->fallbackGreedySacks($samples, $maxWeight, $defaultWeight, $settings);
        }

        return $finalSacks;
    }

    /**
     * Intenta empaquetar un costal a partir de $startIdx recolectando exactamente $targetCoreCapacity
     * muestras con núcleo (más los controles precedentes o intermedios) y absorbiendo los controles
     * inmediatos posteriores si el peso (<= $maxWeight) y el límite global (<= 10) lo permiten.
     *
     * @param array<DrillHoleSample> $samples
     * @param array{nominal: int, max_samples: int, max_meters: float} $rules
     * @return array{nextIdx: int, weight: float, samples: array<string>}|null
     */
    private function tryPackSack(
        array $samples,
        int $startIdx,
        int $targetCoreCapacity,
        array $rules,
        float $maxWeight,
        float $defaultWeight,
        SampleSetting $settings,
        bool $isLastSack
    ): ?array {
        $n               = count($samples);
        $idx             = $startIdx;
        $sackSampleCodes = [];
        $sackWeight      = 0.0;
        $sackMeters      = 0.0;
        $coreInSack      = 0;

        while ($idx < $n && $coreInSack < $targetCoreCapacity) {
            $sample = $samples[$idx];
            $w      = $this->resolveSampleWeight($sample, $settings, $defaultWeight);
            $len    = $this->resolveSampleLength($sample);

            $sackSampleCodes[] = $sample->sample_number;
            $sackWeight        = round($sackWeight + $w, 3);
            $sackMeters        = round($sackMeters + $len, 3);

            if (!$this->isNonCoreControlSample($sample)) {
                $coreInSack++;
            }

            $idx++;
        }

        if ($coreInSack < $targetCoreCapacity) {
            return null;
        }

        // Absorber muestras de control contiguas posteriores si caben dentro del límite de peso y tope global de 10
        while ($idx < $n && $this->isNonCoreControlSample($samples[$idx])) {
            $ctrlSample = $samples[$idx];
            $ctrlWeight = $this->resolveSampleWeight($ctrlSample, $settings, $defaultWeight);
            $nextWeight = round($sackWeight + $ctrlWeight, 3);

            if ($nextWeight <= ($maxWeight + 0.0001) && (count($sackSampleCodes) + 1) <= 10) {
                $sackSampleCodes[] = $ctrlSample->sample_number;
                $sackWeight        = $nextWeight;
                $idx++;
            } else {
                break;
            }
        }

        if ($isLastSack && $idx < $n) {
            return null;
        }

        // Validar restricciones:
        // 1. Peso acumulado <= max_sack_weight (25.0 kg)
        // 2. Muestras totales por costal <= 10 (límite global absoluto)
        // 3. Muestras de núcleo por costal <= max_samples permitido para el diámetro
        // 4. Metraje <= max_meters (con tolerancia de 0.5m)
        $isWeightSafe = ($sackWeight <= ($maxWeight + 0.0001));
        $isCountSafe  = (count($sackSampleCodes) <= 10 && $coreInSack <= $rules['max_samples']);
        $isMetersSafe = ($rules['max_meters'] <= 0 || $sackMeters <= ($rules['max_meters'] + 0.5));

        if (!$isWeightSafe || !$isCountSafe || !$isMetersSafe) {
            return null;
        }

        return [
            'nextIdx' => $idx,
            'weight'  => $sackWeight,
            'samples' => $sackSampleCodes,
        ];
    }

    /**
     * Particiona una sección compuesta exclusivamente por muestras de control respetando peso máximo y límite de 10.
     *
     * @param array<DrillHoleSample> $samples
     * @return array<int, array{number: int, weight: float, samples: array<string>}>
     */
    private function partitionControlOnlySection(
        array $samples,
        float $maxWeight,
        float $defaultWeight,
        SampleSetting $settings
    ): array {
        $n          = count($samples);
        $k          = max(1, (int) ceil($n / 10));
        $finalSacks = [];
        $valid      = false;

        while (!$valid && $k <= $n) {
            $candidateSacks = [];
            $base           = intdiv($n, $k);
            $rem            = $n % $k;
            $idx            = 0;
            $possible       = true;

            for ($s = 1; $s <= $k; $s++) {
                $cap             = ($s <= $rem) ? ($base + 1) : $base;
                $sackSampleCodes = [];
                $sackWeight      = 0.0;

                for ($j = 0; $j < $cap && $idx < $n; $j++) {
                    $sample            = $samples[$idx++];
                    $w                 = $this->resolveSampleWeight($sample, $settings, $defaultWeight);
                    $sackSampleCodes[] = $sample->sample_number;
                    $sackWeight        = round($sackWeight + $w, 3);
                }

                if ($sackWeight > ($maxWeight + 0.0001) || count($sackSampleCodes) > 10) {
                    $possible = false;
                    break;
                }

                $candidateSacks[] = [
                    'number'  => $s,
                    'weight'  => $sackWeight,
                    'samples' => $sackSampleCodes,
                ];
            }

            if ($possible && count($candidateSacks) === $k) {
                $valid      = true;
                $finalSacks = $candidateSacks;
            } else {
                $k++;
            }
        }

        if (!$valid || empty($finalSacks)) {
            return $this->fallbackGreedySacks($samples, $maxWeight, $defaultWeight, $settings);
        }

        return $finalSacks;
    }

    private function resolveSampleLength($sample): float
    {
        return (float) ($sample->sample_length > 0 ? $sample->sample_length : ($sample->length > 0 ? $sample->length : 0));
    }

    /**
     * Respaldo voraz acumulativo exclusivamente por peso en casos atípicos extremos.
     *
     * @param array<DrillHoleSample> $samples
     * @return array<int, array{number: int, weight: float, samples: array<string>}>
     */
    private function fallbackGreedySacks(array $samples, float $maxWeight, float $defaultWeight, SampleSetting $settings): array
    {
        $sacks = [];
        $current = ['number' => 1, 'weight' => 0.0, 'samples' => []];

        foreach ($samples as $sample) {
            $w = $this->resolveSampleWeight($sample, $settings, $defaultWeight);

            if (!empty($current['samples']) && (($current['weight'] + $w) > ($maxWeight + 0.0001))) {
                $sacks[] = $current;
                $current = ['number' => count($sacks) + 1, 'weight' => 0.0, 'samples' => []];
            }

            $current['samples'][] = $sample->sample_number;
            $current['weight']    = round($current['weight'] + $w, 3);
        }

        if (!empty($current['samples'])) {
            $sacks[] = $current;
        }

        return $sacks;
    }

    /**
     * Resuelve el peso real (medido en báscula) o estimado dinámicamente según diámetro y longitud.
     */
    public function resolveSampleWeight($sample, SampleSetting $settings, float $defaultWeight = 1.0): float
    {
        // 1. Si la muestra ya cuenta con peso físico registrado en báscula (> 0), usarlo
        if (!empty($sample->weight) && (float) $sample->weight > 0) {
            return (float) $sample->weight;
        }

        // 2. Muestras de Control (QA/QC)
        $isControl = strtolower((string) $sample->sample_type) === 'control' || !empty($sample->control_type);
        if ($isControl) {
            $controlType = strtolower(trim((string) $sample->control_type));

            if (str_contains($controlType, 'blanco') || str_contains($controlType, 'blank')) {
                return (float) ($settings->blank_weight ?? 3.00);
            }

            if (
                str_contains($controlType, 'estándar')
                || str_contains($controlType, 'estandar')
                || str_contains($controlType, 'standard')
                || str_starts_with($controlType, 'std-')
                || $controlType === 'std'
            ) {
                return (float) ($settings->standard_weight ?? 0.065);
            }

            if (str_contains($controlType, 'duplicado') || str_contains($controlType, 'duplicate')) {
                $ratio = ((float) ($settings->duplicate_ratio ?? 50.0)) / 100.0;

                // Buscar la muestra original vinculada
                $origWeight = null;
                if ($sample->relationLoaded('duplicateSample') && $sample->duplicateSample) {
                    $origWeight = $this->resolveSampleWeight($sample->duplicateSample, $settings, $defaultWeight);
                } elseif (!empty($sample->duplicate_sample_id)) {
                    $orig = DrillHoleSample::find($sample->duplicate_sample_id);
                    if ($orig) {
                        $origWeight = $this->resolveSampleWeight($orig, $settings, $defaultWeight);
                    }
                }

                if ($origWeight !== null && $origWeight > 0) {
                    return round($origWeight * $ratio, 3);
                }

                // Fallback si no se encontró la original vinculada
                return round(3.00 * $ratio, 3);
            }
        }

        // 3. Muestra Original ('O'): calcular por diámetro (core_size) y longitud
        // Priorizar sample_length (recuperación de núcleo), con fallback a length o to_depth - from_depth
        $length = (float) ($sample->sample_length > 0 ? $sample->sample_length : ($sample->length > 0 ? $sample->length : 0));
        if ($length <= 0 && $sample->from_depth !== null && $sample->to_depth !== null) {
            $length = max(0, (float) $sample->to_depth - (float) $sample->from_depth);
        }

        // Determinar core_size (de la muestra o del barreno asociado)
        $coreSize = strtoupper(trim((string) ($sample->core_size ?: $sample->barreno?->core_size)));

        $factor = null;
        if (str_starts_with($coreSize, 'PQ')) {
            $factor = (float) ($settings->factor_pq ?? 7.66);
        } elseif (str_starts_with($coreSize, 'HQ')) {
            $factor = (float) ($settings->factor_hq ?? 4.28);
        } elseif (str_starts_with($coreSize, 'NQ')) {
            $factor = (float) ($settings->factor_nq ?? 2.40);
        } elseif (str_starts_with($coreSize, 'BQ')) {
            $factor = (float) ($settings->factor_bq ?? 1.40);
        }

        if ($factor !== null && $length > 0) {
            return round($length * $factor, 3);
        }

        // 4. Fallback final
        return $defaultWeight;
    }

    /**
     * Rellena la cuadrícula de costales aplicando estilos exactos y asegurando altura de fila uniforme (20pt):
     * - Encabezado del costal: Fondo #2E5C8A, texto blanco en negrita, altura 22pt.
     * - Celdas de muestras: Fondo #F2F2F2, texto centrado con bordes, altura 20pt.
     * - Celdas de inicio de nueva serie de folios: Fondo #FCE4D6 (naranja tenue), texto en negrita y borde #ED7D31.
     */
    private function populateSacksGrid($sheet, array $sacks, array $seriesStarts = []): void
    {
        // Limpiar filas de bloques estáticos pre-diseñados (filas 19 a 48)
        $sheet->removeRow(19, 30);

        if (empty($sacks)) {
            return;
        }

        // Agrupar los costales en bloques de 5
        $sackBlocks = array_chunk($sacks, 5);
        $colsMap    = ['A', 'B', 'C', 'D', 'E'];

        $currentRow = 14; // Fila donde inicia el Bloque 0

        foreach ($sackBlocks as $blockIndex => $blockSacks) {
            // Calcular el número de muestras del costal más lleno en este bloque (mínimo 4)
            $maxSamplesInBlock = 4;
            foreach ($blockSacks as $sack) {
                if (count($sack['samples']) > $maxSamplesInBlock) {
                    $maxSamplesInBlock = count($sack['samples']);
                }
            }

            if ($blockIndex === 0) {
                // Bloque 0: Ya existe en la plantilla (Fila 14 encabezados, 15..18 datos)
                if ($maxSamplesInBlock > 4) {
                    $extraRows = $maxSamplesInBlock - 4;
                    $insertAt  = 19; // Justo después de la fila 18
                    $sheet->insertNewRowBefore($insertAt, $extraRows);
                }

                // Ajustar altura de la fila de encabezado
                $sheet->getRowDimension(14)->setRowHeight(22);

                // Aplicar estilo de encabezado y muestras para Bloque 0
                foreach ($blockSacks as $sackInBlockIdx => $sack) {
                    $colLetter  = $colsMap[$sackInBlockIdx];
                    $headerCell = "{$colLetter}14";
                    $sheet->setCellValue($headerCell, "COSTAL " . ($sack['number']));
                    $this->applySackHeaderStyle($sheet, $headerCell, 14);

                    foreach ($sack['samples'] as $sampleIdx => $sampleCode) {
                        $dataRow  = 15 + $sampleIdx;
                        $dataCell = "{$colLetter}{$dataRow}";
                        $sheet->setCellValue($dataCell, $sampleCode);

                        if (!empty($seriesStarts[$sampleCode])) {
                            $this->applyNewSeriesCellStyle($sheet, $dataCell, $dataRow);
                        } else {
                            $this->applySampleCellStyle($sheet, $dataCell, $dataRow);
                        }
                    }
                }

                // Asegurar que cualquier celda de muestra vacía en el bloque 0 tenga también altura uniforme de 20pt
                for ($r = 0; $r < $maxSamplesInBlock; $r++) {
                    $sheet->getRowDimension(15 + $r)->setRowHeight(20);
                }

                $currentRow = 14 + 1 + $maxSamplesInBlock; // Siguiente fila disponible
            } else {
                // Bloques 1, 2, 3... (Costales 6-10, 11-15, etc.): Insertar bloque dinámico completo
                $totalBlockRows = 1 + $maxSamplesInBlock; // 1 header + N data rows
                $sheet->insertNewRowBefore($currentRow, $totalBlockRows);

                // 1. Configurar fila de encabezados del nuevo bloque
                $headerRow = $currentRow;
                $sheet->getRowDimension($headerRow)->setRowHeight(22);

                foreach ($blockSacks as $sackInBlockIdx => $sack) {
                    $colLetter  = $colsMap[$sackInBlockIdx];
                    $headerCell = "{$colLetter}{$headerRow}";
                    $sheet->setCellValue($headerCell, "COSTAL " . ($sack['number']));
                    $this->applySackHeaderStyle($sheet, $headerCell, $headerRow);
                }

                // 2. Configurar filas de datos y escribir muestras
                for ($r = 0; $r < $maxSamplesInBlock; $r++) {
                    $sheet->getRowDimension($headerRow + 1 + $r)->setRowHeight(20);
                }

                foreach ($blockSacks as $sackInBlockIdx => $sack) {
                    $colLetter = $colsMap[$sackInBlockIdx];
                    foreach ($sack['samples'] as $sampleIdx => $sampleCode) {
                        $dataRow  = $headerRow + 1 + $sampleIdx;
                        $dataCell = "{$colLetter}{$dataRow}";
                        $sheet->setCellValue($dataCell, $sampleCode);

                        if (!empty($seriesStarts[$sampleCode])) {
                            $this->applyNewSeriesCellStyle($sheet, $dataCell, $dataRow);
                        } else {
                            $this->applySampleCellStyle($sheet, $dataCell, $dataRow);
                        }
                    }
                }

                $currentRow = $headerRow + $totalBlockRows;
            }
        }
    }

    /**
     * Detecta los números de muestra que inician una nueva serie de folios:
     * - Cuando cambia el prefijo alfabético del folio (ej. ML vs NV)
     * - Cuando existe un salto numérico no consecutivo (ej. ML157999 a ML170000)
     *
     * @param iterable<DrillHoleSample> $samples
     * @return array<string, bool> Mapa [sample_number => true]
     */
    public function detectSeriesStarts($samples): array
    {
        $seriesStarts = [];
        $prevPrefix   = null;
        $prevNum      = null;

        $sampleList = is_array($samples)
            ? array_values($samples)
            : (method_exists($samples, 'values') ? $samples->values()->all() : iterator_to_array($samples));

        foreach ($sampleList as $i => $sample) {
            $sampleNumber = trim((string) ($sample->sample_number ?? ''));
            $prefix       = '';
            $numeric      = null;

            if (preg_match('/^([A-Za-z_-]*?)(\d+)$/', $sampleNumber, $matches)) {
                $prefix  = $matches[1];
                $numeric = (int) $matches[2];
            }

            if ($i > 0) {
                $isPrefixChange   = ($prevPrefix !== null && $prefix !== $prevPrefix);
                $isNonConsecutive = ($numeric !== null && $prevNum !== null && $numeric !== ($prevNum + 1));

                if ($isPrefixChange || $isNonConsecutive) {
                    $seriesStarts[$sampleNumber] = true;
                }
            }

            $prevPrefix = $prefix;
            $prevNum    = $numeric;
        }

        return $seriesStarts;
    }

    /**
     * Aplica el estilo requerido para la celda de inicio de nueva serie de folios
     * (Fondo naranja tenue #FCE4D6, texto en negrita #782800 y borde visible #ED7D31) y fija la altura a 20pt.
     */
    public function applyNewSeriesCellStyle($sheet, string $cellCoordinate, int $row): void
    {
        $sheet->getRowDimension($row)->setRowHeight(20);
        $sheet->getStyle($cellCoordinate)->applyFromArray([
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFFCE4D6'],
            ],
            'font' => [
                'bold'  => true,
                'color' => ['argb' => 'FF782800'],
                'size'  => 11,
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_MEDIUM,
                    'color'       => ['argb' => 'FFED7D31'],
                ],
            ],
        ]);
    }

    /**
     * Aplica el estilo requerido para el encabezado del costal (#2E5C8A, texto blanco centrado en negrita) y fija la altura a 22pt.
     */
    private function applySackHeaderStyle($sheet, string $cellCoordinate, int $row): void
    {
        $sheet->getRowDimension($row)->setRowHeight(22);
        $sheet->getStyle($cellCoordinate)->applyFromArray([
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FF2E5C8A'],
            ],
            'font' => [
                'bold'  => true,
                'color' => ['argb' => 'FFFFFFFF'],
                'size'  => 11,
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color'       => ['argb' => 'FF1B365D'],
                ],
            ],
        ]);
    }

    /**
     * Aplica el estilo requerido para la celda de muestra (#F2F2F2, texto centrado) y fija la altura a 20pt.
     */
    private function applySampleCellStyle($sheet, string $cellCoordinate, int $row): void
    {
        $sheet->getRowDimension($row)->setRowHeight(20);
        $sheet->getStyle($cellCoordinate)->applyFromArray([
            'fill' => [
                'fillType'   => Fill::FILL_SOLID,
                'startColor' => ['argb' => 'FFF2F2F2'],
            ],
            'font' => [
                'bold'  => false,
                'color' => ['argb' => 'FF000000'],
                'size'  => 11,
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical'   => Alignment::VERTICAL_CENTER,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color'       => ['argb' => 'FFD9D9D9'],
                ],
            ],
        ]);
    }
}

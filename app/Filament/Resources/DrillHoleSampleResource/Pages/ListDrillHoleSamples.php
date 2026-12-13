<?php

namespace App\Filament\Resources\DrillHoleSampleResource\Pages;

use App\Filament\Resources\DrillHoleSampleResource;
use App\Filament\Resources\DrillHoleSampleResource\Widgets\DrillHoleSampleStats;
use App\Models\DrillHoleSample;
use App\Models\StandardSample;
use App\Models\User;
use App\Notifications\BulkImportSummaryNotification;
use App\Services\SampleValidationService;
use Filament\Actions;
use Filament\Forms;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Notification as FacadesNotification;
use Illuminate\Support\Facades\Storage;

class ListDrillHoleSamples extends ListRecords
{
    protected static string $resource = DrillHoleSampleResource::class;

    protected function getHeaderWidgets(): array
    {
        return [
            DrillHoleSampleStats::class,
        ];
    }

    /**
     * Determina si un valor de control_type del CSV corresponde a un Blanco.
     * Cubre: BLANK, BLANCO, BLK, BCO, BLANK-ML, BLANK-SN, BLANK-algo, etc.
     */
    protected function isBlankControlType(string $value): bool
    {
        $upper = strtoupper(trim($value));

        if (in_array($upper, ['BLANK', 'BLANCO', 'BLK', 'BCO'])) {
            return true;
        }

        if (str_starts_with($upper, 'BLANK-')) {
            return true;
        }

        return false;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('import_csv')
                ->label('Importar CSV')
                ->icon('heroicon-o-arrow-up-tray')
                ->color('primary')
                ->form([
                    FileUpload::make('csv_file')
                        ->label('Archivo CSV')
                        ->disk('local')
                        ->directory('imports')
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel'])
                        ->required(),

                    DateTimePicker::make('sampled_at')
                        ->label('Fecha de Muestreo')
                        ->required()
                        ->default(now())
                        ->helperText('Fecha y hora en que se realizó el muestreo de este lote.'),
                ])
                ->action(function (array $data, SampleValidationService $service) {
                    try {
                    $csvFilePath = is_array($data['csv_file']) ? reset($data['csv_file']) : $data['csv_file'];
                    if ($csvFilePath instanceof \Livewire\Features\SupportFileUploads\TemporaryUploadedFile || $csvFilePath instanceof \Illuminate\Http\UploadedFile) {
                        $path = $csvFilePath->getRealPath();
                    } else {
                        $path = Storage::disk('local')->path($csvFilePath);
                    }
                    $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);

                    if (!file_exists($path)) {
                        Notification::make()->title('Error al leer el archivo.')->danger()->send();
                        return;
                    }

                    $file = @fopen($path, 'r');
                    if (!$file) {
                        Notification::make()->title('Error al abrir el archivo.')->danger()->send();
                        return;
                    }

                    $header = fgetcsv($file);

                    if (!$header) {
                        Notification::make()->title('Archivo vacío o incorrecto.')->danger()->send();
                        return;
                    }

                    // BOM removal y normalización de encabezados
                    $header[0]         = preg_replace('/[\x00-\x1F\x80-\xFF]/', '', $header[0]);
                    $normalizedHeaders = array_map(fn($h) => strtolower(trim($h)), $header);

                    // Leer todas las filas en memoria
                    $rows = [];
                    while (($row = fgetcsv($file)) !== false) {
                        if (array_filter($row) === []) {
                            continue;
                        }
                        $rows[] = array_combine($normalizedHeaders, array_pad($row, count($normalizedHeaders), null));
                    }
                    fclose($file);

                    if (empty($rows)) {
                        Notification::make()->title('El CSV no contiene datos.')->danger()->send();
                        return;
                    }

                    // ─── VALIDACIÓN 1: Columna bhid presente ─────────────────────────
                    $bhidList = collect($rows)->pluck('bhid')->filter()->unique()->values()->toArray();
                    if (empty($bhidList)) {
                        Notification::make()->title('El CSV no contiene la columna BHID o está vacía.')->danger()->send();
                        return;
                    }

                    // ─── VALIDACIÓN 2: Barrenos existen en BD ────────────────────────
                    $existingBarrenos = \App\Models\DrillHole::whereIn('nombre_barreno', $bhidList)
                        ->get()->keyBy('nombre_barreno');
                    $missingBarrenos = array_diff($bhidList, $existingBarrenos->keys()->toArray());

                    if (count($missingBarrenos) > 0) {
                        Notification::make()
                            ->title('Error: Barrenos no encontrados en el sistema')
                            ->body('Los siguientes barrenos no existen. Crea primero los barrenos: ' . implode(', ', $missingBarrenos))
                            ->danger()->persistent()->send();
                        return;
                    }

                    // ─── VALIDACIÓN 3: Barrenos tienen proyecto_id ───────────────────
                    $barrenosSinProyecto = $existingBarrenos
                        ->filter(fn($b) => is_null($b->proyecto_id))
                        ->pluck('nombre_barreno')->toArray();

                    if (count($barrenosSinProyecto) > 0) {
                        Notification::make()
                            ->title('Error: Barrenos sin proyecto asignado')
                            ->body('Edita estos barrenos y asígnales un proyecto primero: ' . implode(', ', $barrenosSinProyecto))
                            ->danger()->persistent()->send();
                        return;
                    }

                    // ─── VALIDACIÓN 4: Sin muestras previas en esos barrenos ─────────
                    $barrenoIds          = $existingBarrenos->pluck('id')->toArray();
                    $barrenosConMuestras = DrillHoleSample::whereIn('barreno_id', $barrenoIds)
                        ->select('barreno_id')->distinct()->pluck('barreno_id')->toArray();

                    if (count($barrenosConMuestras) > 0) {
                        $nombres = $existingBarrenos->whereIn('id', $barrenosConMuestras)->pluck('nombre_barreno')->toArray();
                        Notification::make()
                            ->title('Error: Muestras ya capturadas')
                            ->body('Ya existen muestras para: ' . implode(', ', $nombres))
                            ->danger()->persistent()->send();
                        return;
                    }

                    // ─── VALIDACIÓN 4.0: Sin espacios en números de muestra ───────────
                    $samplesWithSpaces = [];
                    foreach ($rows as $r) {
                        $sNum = trim((string) ($r['sample_number'] ?? ''));
                        if ($sNum !== '' && DrillHoleSample::containsWhitespace($sNum)) {
                            $samplesWithSpaces[] = $sNum;
                        }
                    }

                    $samplesWithSpaces = array_values(array_unique($samplesWithSpaces));
                    if (count($samplesWithSpaces) > 0) {
                        Notification::make()
                            ->title('Error: Números de muestra con espacios')
                            ->body('Los números de muestra no pueden contener espacios. Corrige los siguientes folios en el CSV antes de importar: ' . implode(', ', array_slice($samplesWithSpaces, 0, 10)) . (count($samplesWithSpaces) > 10 ? '...' : '') . '.')
                            ->danger()->persistent()->send();
                        return;
                    }

                    // ─── VALIDACIÓN 4.1: Sin números de muestra duplicados dentro del CSV ─
                    $rawCsvSampleNumbers = [];
                    foreach ($rows as $r) {
                        $sNum = trim((string)($r['sample_number'] ?? ''));
                        if ($sNum !== '') {
                            $rawCsvSampleNumbers[] = $sNum;
                        }
                    }

                    $csvUpperCounts = array_count_values(array_map('mb_strtoupper', $rawCsvSampleNumbers));
                    $batchDuplicates = array_keys(array_filter($csvUpperCounts, fn($c) => $c > 1));

                    if (count($batchDuplicates) > 0) {
                        Notification::make()
                            ->title('Error: Números de muestra duplicados en el CSV')
                            ->body('El archivo contiene folios repetidos: ' . implode(', ', array_slice($batchDuplicates, 0, 10)) . (count($batchDuplicates) > 10 ? '...' : '') . '. Corrige el archivo antes de importar.')
                            ->danger()->persistent()->send();
                        return;
                    }

                    // ─── VALIDACIÓN 4.2: Sin colisión con muestras de la BD (DrillHoleSample / HistoricalSample) ─
                    $projectIds = $existingBarrenos->pluck('proyecto_id')->filter()->unique()->values()->toArray();
                    $uniqueSampleNumbers = array_values(array_unique($rawCsvSampleNumbers));

                    if (!empty($uniqueSampleNumbers) && !empty($projectIds)) {
                        $existingInDhs = DrillHoleSample::whereIn('proyecto_id', $projectIds)
                            ->whereIn('sample_number', $uniqueSampleNumbers)
                            ->with('barreno:id,nombre_barreno')
                            ->get(['id', 'proyecto_id', 'barreno_id', 'sample_number']);

                        if ($existingInDhs->isNotEmpty()) {
                            $conflicts = $existingInDhs->map(function ($s) {
                                $bName = $s->barreno?->nombre_barreno ?? 'ID ' . $s->barreno_id;
                                return "{$s->sample_number} (en barreno {$bName})";
                            })->take(10)->implode(', ');

                            $extra = $existingInDhs->count() > 10 ? ' y ' . ($existingInDhs->count() - 10) . ' más' : '';

                            Notification::make()
                                ->title('Error: Muestras ya registradas en el proyecto')
                                ->body("Los siguientes números de muestra ya existen en el sistema para este proyecto: {$conflicts}{$extra}. No se pueden duplicar folios.")
                                ->danger()->persistent()->send();
                            return;
                        }

                        $existingInHist = \App\Models\HistoricalSample::where(function ($q) use ($projectIds) {
                                $q->whereIn('proyecto_id', $projectIds)
                                  ->orWhereNull('proyecto_id');
                            })
                            ->whereIn('sample_number', $uniqueSampleNumbers)
                            ->pluck('sample_number')
                            ->take(10)
                            ->toArray();

                        if (!empty($existingInHist)) {
                            Notification::make()
                                ->title('Error: Muestras existentes en el registro histórico')
                                ->body('Los siguientes folios ya existen en el catálogo histórico de muestras: ' . implode(', ', $existingInHist) . '. Asigne folios no utilizados.')
                                ->danger()->persistent()->send();
                            return;
                        }
                    }

                    // ─── VALIDACIÓN 5: Estándares referenciados existen en catálogo ──
                    // Mapa de sample_numbers que vienen en el CSV (para detección de duplicados)
                    $csvSampleNumbers = collect($rows)->pluck('sample_number')->filter()->flip()->toArray();

                    $standardNamesInCsv = [];
                    foreach ($rows as $row) {
                        $sampleType  = strtoupper(trim($row['sample_type'] ?? ''));
                        $controlType = trim($row['control_type'] ?? '');

                        if (empty($controlType) || $sampleType !== 'CONTROL') {
                            continue;
                        }
                        if ($this->isBlankControlType($controlType)) {
                            continue;
                        }
                        // Si coincide con un sample_number del CSV → es duplicado, no estándar
                        if (isset($csvSampleNumbers[$controlType])) {
                            continue;
                        }

                        $standardNamesInCsv[] = $controlType;
                    }
                    $standardNamesInCsv = array_unique($standardNamesInCsv);

                    $missingStandards = [];
                    $standardsByName  = [];
                    if (!empty($standardNamesInCsv)) {
                        $foundStandards  = StandardSample::whereIn('standard_name', $standardNamesInCsv)->get();
                        $standardsByName = $foundStandards->keyBy('standard_name')->toArray();
                        $missingStandards = array_diff($standardNamesInCsv, array_keys($standardsByName));
                    }

                    if (count($missingStandards) > 0) {
                        Notification::make()
                            ->title('Error: Estándares no encontrados en el catálogo')
                            ->body('Da de alta primero estos estándares en el sistema: ' . implode(', ', $missingStandards))
                            ->danger()->persistent()->send();
                        return;
                    }

                    // ─── INSERCIÓN ───────────────────────────────────────────────────
                    // Se insertan primero los originales, luego los controles.
                    // Esto garantiza que cuando se inserte un Duplicate, el ID de la muestra
                    // original (que puede venir en el mismo CSV) ya esté disponible.

                    $userId    = auth()->id();
                    $sampledAt = $data['sampled_at'];

                    // Mapa: sample_number → ID insertado en BD
                    $insertedSampleIds = [];
                    $importedCount     = 0;
                    $lowRecoveryAutoCount = 0;

                    $originalRows = [];
                    $controlRows  = [];

                    foreach ($rows as $row) {
                        if (strtoupper(trim($row['sample_type'] ?? 'O')) === 'CONTROL') {
                            $controlRows[] = $row;
                        } else {
                            $originalRows[] = $row;
                        }
                    }

                    // Helper: construye el payload base de una muestra
                    $buildBase = function (array $row) use ($existingBarrenos, $userId, $sampledAt, &$lowRecoveryAutoCount): array {
                        $barreno = $existingBarrenos[$row['bhid']];

                        // ── Función auxiliar: busca el primer alias encontrado ──────────
                        $col = function (array $aliases) use ($row): ?float {
                            foreach ($aliases as $alias) {
                                if (isset($row[$alias]) && trim((string) $row[$alias]) !== '') {
                                    return (float) $row[$alias];
                                }
                            }
                            return null;
                        };

                        $colStr = function (array $aliases) use ($row): ?string {
                            foreach ($aliases as $alias) {
                                if (isset($row[$alias]) && trim((string) $row[$alias]) !== '') {
                                    return trim($row[$alias]);
                                }
                            }
                            return null;
                        };

                        // Mapeo tolerante a variantes de nombre de columna CSV:
                        // from_depth   → from, from_depth
                        // to_depth     → to, to_depth
                        // length       → drilled_length, drilled_len, length
                        // sample_length→ sample_length, samp_len, recovery
                        // weight       → wght, weight, peso
                        // comments     → comments, comment, comentarios
                        $fromDepth  = $col(['from',           'from_depth']);
                        $toDepth    = $col(['to',             'to_depth']);
                        $drilledLen = $col(['drilled_length', 'drilled_len', 'length']);
                        $sampleLen  = $col(['sample_length',  'samp_len',   'recovery']);
                        $weight     = $col(['wght',           'weight',     'peso']);
                        $comments   = $colStr(['comments',   'comment',    'comentarios']);

                        // Si el CSV tiene FROM y TO pero no DRILLED_LENGTH, calcularlo
                        if ($drilledLen === null && $fromDepth !== null && $toDepth !== null && $toDepth > $fromDepth) {
                            $drilledLen = round($toDepth - $fromDepth, 3);
                        }

                        // Baja recuperación (sample_length < length): autocompletar comentario si viene vacío
                        $sampleTypeUpper = strtoupper(trim((string) ($row['sample_type'] ?? 'O')));
                        if (
                            $sampleTypeUpper !== 'CONTROL' &&
                            ($comments === null || trim((string) $comments) === '') &&
                            \App\Models\DrillHoleSample::isLowRecovery($drilledLen, $sampleLen)
                        ) {
                            $comments = \App\Models\DrillHoleSample::LOW_RECOVERY_COMMENT;
                            $lowRecoveryAutoCount++;
                        }

                        return [
                            'user_id'                => $userId,
                            'editor_id'              => null,
                            'capture_source'         => 'import',
                            'status'                 => 'draft',
                            'errors'                 => null,
                            'barreno_id'             => $barreno->id,
                            'proyecto_id'            => $barreno->proyecto_id,
                            'work_order_id'          => null,
                            'qr_token'               => null,
                            'from_depth'             => $fromDepth,
                            'to_depth'               => $toDepth,
                            'length'                 => $drilledLen,
                            'sample_length'          => $sampleLen,
                            'sample_number'          => isset($row['sample_number']) && trim((string)$row['sample_number']) !== '' ? trim((string)$row['sample_number']) : null,
                            'sample_type'            => $row['sample_type']   ?? 'O',
                            'weight'                 => $weight,
                            'comentarios'            => $comments,
                            'sampled_at'             => $sampledAt,
                            'core_size'              => null,
                            'hole_status'            => null,
                            'sent_date'              => null,
                            'sampling_assistant'     => null,
                            'bags'                   => null,
                            'sacks'                  => null,
                            'responsible_supervisor' => null,
                            'bags_sacks_status'      => null,
                            'is_archived'            => false,
                            'control_type'           => null,
                            'standard_sample_id'     => null,
                            'duplicate_sample_id'    => null,
                        ];
                    };

                    \Illuminate\Support\Facades\DB::transaction(function () use ($originalRows, $controlRows, $buildBase, &$insertedSampleIds, &$importedCount, $csvSampleNumbers, $standardsByName) {
                        // Paso A — Insertar originales (O / Composite)
                        foreach ($originalRows as $row) {
                            $payload = $buildBase($row);
                            $sample  = DrillHoleSample::create($payload);

                            if (!empty($payload['sample_number'])) {
                                $insertedSampleIds[$payload['sample_number']] = $sample->id;
                            }
                            $importedCount++;
                        }

                        // Paso B — Insertar controles resolviendo tipo
                        foreach ($controlRows as $row) {
                            $payload    = $buildBase($row);
                            $controlRaw = trim($row['control_type'] ?? '');

                            // Los controles no tienen profundidades
                            $payload['from_depth']    = null;
                            $payload['to_depth']      = null;
                            $payload['length']        = null;
                            $payload['sample_length'] = null;

                            if ($this->isBlankControlType($controlRaw)) {
                                // ── BLANCO: conservar el valor tal cual viene del CSV (ej. BLANK-ML)
                                $payload['control_type'] = strtoupper(trim($controlRaw));

                            } elseif (isset($csvSampleNumbers[$controlRaw])) {
                                // ── DUPLICADO: el control_type coincide con un sample_number del CSV
                                $payload['control_type']        = 'Duplicate';
                                $payload['duplicate_sample_id'] = $insertedSampleIds[$controlRaw] ?? null;

                            } else {
                                // ── ESTÁNDAR: buscar en catálogo
                                $payload['control_type']      = 'Standard';
                                $payload['standard_sample_id'] = $standardsByName[$controlRaw]['id'] ?? null;
                            }

                            DrillHoleSample::create($payload);
                            $importedCount++;
                        }
                    });

                    Notification::make()
                        ->title("{$importedCount} muestras importadas correctamente.")
                        ->success()
                        ->send();

                    if ($lowRecoveryAutoCount > 0) {
                        Notification::make()
                            ->title("⚠️ Baja recuperación detectada en {$lowRecoveryAutoCount} muestra(s)")
                            ->body("Se detectaron muestras con Sample Length < Length cuyo campo Comentarios venía vacío. Se les aplicó automáticamente el comentario 'baja recuperacion'. Revisa la bandeja de borradores para más detalle.")
                            ->warning()
                            ->persistent()
                            ->send();
                    }

                    // ── Validación automática inmediata ─────────────────
                    // Se corre sin esperar que el usuario pulse "Validar"
                    $service->validateDraftsForUser($userId);

                    $errorsCount = DrillHoleSample::where('user_id', $userId)
                        ->where('status', 'draft')
                        ->where('capture_source', 'import')
                        ->whereNotNull('errors')
                        ->count();

                    if ($errorsCount > 0) {
                        Notification::make()
                            ->title("{$errorsCount} registros con problemas detectados")
                            ->body('Revisa los registros marcados en rojo antes de oficializar.')
                            ->warning()
                            ->persistent()
                            ->send();
                    } else {
                        Notification::make()
                            ->title('Validación completada — sin errores detectados.')
                            ->success()
                            ->send();
                    }

                    // Notificación persistente a campana
                    $importUsers = User::where(function ($q) {
                        $q->whereHas('roles', fn($rq) => $rq->whereIn('name', ['super_admin', 'Admin CoreFlow', 'Administrador', 'Admin']))
                          ->orWhere('id', auth()->id());
                    })->get()->unique('id');

                    if ($importUsers->isNotEmpty()) {
                        FacadesNotification::send(
                            $importUsers,
                            new BulkImportSummaryNotification(
                                'Muestras',
                                $importedCount,
                                $errorsCount,
                                '/admin/drill-hole-samples'
                            )
                        );
                    }

                    $this->dispatch('databaseNotificationsSent');
                    } catch (\Throwable $e) {
                        \Illuminate\Support\Facades\Log::error('[ImportDrillHoleSamples] Error inesperado: ' . $e->getMessage(), [
                            'file'  => $e->getFile(),
                            'line'  => $e->getLine(),
                            'trace' => $e->getTraceAsString(),
                        ]);
                        Notification::make()
                            ->title('Error al procesar el archivo')
                            ->body('Ocurrió un error inesperado: ' . $e->getMessage())
                            ->danger()
                            ->persistent()
                            ->send();
                    }
                }),

            Actions\Action::make('validate_data')
                ->label('Validar Datos')
                ->icon('heroicon-o-check-circle')
                ->color('warning')
                ->action(function (SampleValidationService $service) {
                    $userId = auth()->id();
                    $service->validateDraftsForUser($userId);

                    $errorsCount = DrillHoleSample::where('user_id', $userId)
                        ->where('status', 'draft')
                        ->where('capture_source', 'import')
                        ->whereNotNull('errors')
                        ->count();

                    if ($errorsCount > 0) {
                        Notification::make()
                            ->title("{$errorsCount} registros con observaciones detectadas")
                            ->body('Revisa los registros marcados en rojo. Si incluyen GAPs sin validar, el personal autorizado (Geología, Supervisión o Administración) puede validarlos en Barrenos y se notificó automáticamente.')
                            ->warning()
                            ->persistent()
                            ->send();
                    } else {
                        Notification::make()
                            ->title('Validación completada — sin errores detectados.')
                            ->success()
                            ->send();
                    }
                }),

            Actions\Action::make('officialize_data')
                ->label('Acreditar / Oficializar')
                ->icon('heroicon-o-shield-check')
                ->color('success')
                ->requiresConfirmation()
                ->action(function (SampleValidationService $service) {
                    $userId = auth()->id();

                    // Re-validar antes de intentar oficializar para asegurar que las notificaciones de GAP se emitan
                    $service->validateDraftsForUser($userId);

                    $baseQuery = DrillHoleSample::where('user_id', $userId)
                        ->where('status', 'draft')
                        ->where('capture_source', 'import');

                    $totalDrafts = (clone $baseQuery)->count();
                    if ($totalDrafts === 0) {
                        Notification::make()
                            ->title('No hay registros para oficializar.')
                            ->warning()
                            ->send();
                        return;
                    }

                    $draftsWithErrors = (clone $baseQuery)->whereNotNull('errors')->count();
                    $draftsWithoutWorkOrder = (clone $baseQuery)->whereNull('work_order_id')->count();
                    $draftsWithoutCoreSize = (clone $baseQuery)->eligibleForCoreSize()->whereNull('core_size')->count();

                    if ($draftsWithErrors > 0 || $draftsWithoutWorkOrder > 0 || $draftsWithoutCoreSize > 0) {
                        $messages = [];
                        $hasGapError = false;

                        if ($draftsWithErrors > 0) {
                            $messages[] = "• {$draftsWithErrors} registros con errores pendientes por corregir.";
                            $sampleWithErrors = (clone $baseQuery)->whereNotNull('errors')->first();
                            if ($sampleWithErrors && is_array($sampleWithErrors->errors)) {
                                $errorStr = implode(' ', $sampleWithErrors->errors);
                                if (str_contains($errorStr, 'GAP')) {
                                    $hasGapError = true;
                                }
                            }
                        }
                        if ($draftsWithoutWorkOrder > 0) {
                            $messages[] = "• {$draftsWithoutWorkOrder} muestras sin Orden de Trabajo (Work Order) asignada.";
                        }
                        if ($draftsWithoutCoreSize > 0) {
                            $messages[] = "• {$draftsWithoutCoreSize} muestras sin Core Size (Tamaño de Núcleo) asignado.";
                        }

                        Notification::make()
                            ->title('No se puede oficializar')
                            ->body("Corrige los siguientes problemas antes de proceder:\n" . implode("\n", $messages))
                            ->danger()
                            ->persistent()
                            ->send();

                        if ($hasGapError) {
                            Notification::make()
                                ->title('Solicitud de Validación Enviada')
                                ->body('Se ha enviado una notificación al personal autorizado (Geología, Supervisión o Administración) para validar el tramo sin información en Barrenos.')
                                ->info()
                                ->send();
                        }

                        return;
                    }

                    DrillHoleSample::where('user_id', $userId)
                        ->where('status', 'draft')
                        ->where('capture_source', 'import')
                        ->update(['status' => 'official']);

                    Notification::make()
                        ->title('Los datos han sido acreditados oficialmente.')
                        ->success()
                        ->send();
                }),

            Actions\Action::make('assign_core_size_header')
                ->label('Asignar Core Size')
                ->icon('heroicon-o-circle-stack')
                ->color('info')
                ->form([
                    Forms\Components\Radio::make('scope')
                        ->label('Aplicar a')
                        ->options([
                            'all'    => 'Todas las muestras importadas del barreno',
                            'range'  => 'Rango de muestras (Muestra Inicio X a Muestra Fin Y)',
                            'single' => 'Muestra única',
                        ])
                        ->default('range')
                        ->live(),

                    Forms\Components\TextInput::make('sample_start')
                        ->label('Muestra Inicio (X)')
                        ->placeholder('Ej: ML157100')
                        ->required(fn(Get $get) => in_array($get('scope'), ['range', 'single']))
                        ->hidden(fn(Get $get) => $get('scope') === 'all'),

                    Forms\Components\TextInput::make('sample_end')
                        ->label('Muestra Fin (Y)')
                        ->placeholder('Ej: ML157110')
                        ->required(fn(Get $get) => $get('scope') === 'range')
                        ->hidden(fn(Get $get) => $get('scope') !== 'range'),

                    Forms\Components\Select::make('core_size')
                        ->label('Tamaño de Núcleo (Core Size)')
                        ->options(DrillHoleSample::CORE_SIZE_OPTIONS)
                        ->required()
                        ->native(false),
                ])
                ->modalHeading('Asignar Core Size masivo')
                ->modalDescription('Selecciona las muestras y el Core Size a aplicar.')
                ->action(function (array $data, SampleValidationService $service) {
                    $userId = auth()->id();
                    $baseQuery = DrillHoleSample::where('user_id', $userId)
                        ->where('status', 'draft')
                        ->where('capture_source', 'import')
                        ->where('is_archived', false)
                        ->whereDoesntHave('workOrder', fn($q) => $q->where('sent_to_lab', true)->orWhereHas('drillHoleSamples', fn($s) => $s->where('is_archived', true)));

                    $scope     = $data['scope'] ?? 'all';
                    $coreSize  = $data['core_size'];
                    $targetIds = [];

                    if ($scope === 'all') {
                        $targetIds = (clone $baseQuery)->pluck('id')->all();
                    } elseif ($scope === 'single') {
                        $sampleStart = trim((string) ($data['sample_start'] ?? ''));
                        $targetIds = (clone $baseQuery)
                            ->where('sample_number', $sampleStart)
                            ->pluck('id')
                            ->all();
                    } elseif ($scope === 'range') {
                        $sampleStart = trim((string) ($data['sample_start'] ?? ''));
                        $sampleEnd   = trim((string) ($data['sample_end'] ?? ''));

                        $draftSamples = (clone $baseQuery)->get(['id', 'sample_number']);
                        $targetIds    = $this->getSampleIdsInRange($draftSamples, $sampleStart, $sampleEnd);
                    }

                    $updatedCount = 0;
                    if (!empty($targetIds)) {
                        $updatedCount = DrillHoleSample::whereIn('id', $targetIds)
                            ->eligibleForCoreSize()
                            ->update(['core_size' => $coreSize]);

                        DrillHoleSample::whereIn('id', $targetIds)
                            ->ineligibleForCoreSize()
                            ->update(['core_size' => null]);
                    }

                    // Re-validar los borradores del usuario
                    $service->validateDraftsForUser($userId);

                    Notification::make()
                        ->title("Core Size {$coreSize} asignado a {$updatedCount} muestra(s).")
                        ->success()
                        ->send();
                }),
        ];
    }

    protected function getSampleIdsInRange($samples, string $startStr, string $endStr): array
    {
        $startStr = strtoupper(trim($startStr));
        $endStr   = strtoupper(trim($endStr));

        if ($startStr === $endStr) {
            return $samples->filter(fn($s) => strtoupper(trim((string) $s->sample_number)) === $startStr)
                ->pluck('id')->toArray();
        }

        $extractNum = function ($str) {
            if (preg_match('/(\d+)/', $str, $matches)) {
                return (int) $matches[1];
            }
            return null;
        };

        $numStart = $extractNum($startStr);
        $numEnd   = $extractNum($endStr);

        if ($numStart !== null && $numEnd !== null && $numStart > $numEnd) {
            $tmp = $numStart;
            $numStart = $numEnd;
            $numEnd = $tmp;
        }

        $matched = [];
        $inRange = false;

        foreach ($samples as $sample) {
            $numStr = strtoupper(trim((string) $sample->sample_number));
            $numVal = $extractNum($numStr);

            if ($numStart !== null && $numEnd !== null && $numVal !== null) {
                if ($numVal >= $numStart && $numVal <= $numEnd) {
                    $matched[] = $sample->id;
                }
            } else {
                if ($numStr === $startStr || $numStr === $endStr) {
                    $inRange = !$inRange;
                    $matched[] = $sample->id;
                    continue;
                }
                if ($inRange) {
                    $matched[] = $sample->id;
                }
            }
        }

        return $matched;
    }
}

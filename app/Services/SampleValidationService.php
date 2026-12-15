<?php

namespace App\Services;

use App\Models\DrillHoleSample;
use Illuminate\Support\Facades\DB;

class SampleValidationService
{
    /**
     * Valida todos los borradores de importación para un usuario específico.
     * Actualiza la columna `errors` en la BD por cada registro.
     */
    public function validateDraftsForUser(int $userId): void
    {
        $drafts = DrillHoleSample::where('user_id', $userId)
            ->where('status', 'draft')
            ->where('capture_source', 'import')
            ->get();

        $this->executeValidationOnSamples($drafts);
    }

    /**
     * Valida todos los borradores de importación para un barreno específico.
     * Actualiza la columna `errors` en la BD por cada registro.
     */
    public function validateDraftsForBarreno(int $barrenoId): void
    {
        $drafts = DrillHoleSample::where('barreno_id', $barrenoId)
            ->where(function ($q) {
                $q->where('status', 'draft')
                  ->orWhereNull('status');
            })
            ->get();

        $this->executeValidationOnSamples($drafts);
    }

    /**
     * Motor central de validación transaccional sobre un conjunto de muestras borrador.
     */
    public function executeValidationOnSamples(\Illuminate\Support\Collection $drafts): void
    {
        if ($drafts->isEmpty()) {
            return;
        }

        // Para detección de duplicados dentro del lote (Regla g)
        $sampleNumbers = $drafts->pluck('sample_number')->filter()->toArray();
        $sampleNumberCounts = array_count_values($sampleNumbers);

        // Agrupar por barreno para verificar traslapes (Regla a)
        $groupedByBarreno = $drafts->groupBy('barreno_id');

        DB::transaction(function () use ($drafts, $groupedByBarreno, $sampleNumberCounts) {
            foreach ($groupedByBarreno as $barrenoId => $samples) {

                // Precalcular traslapes: solo sobre originales con from/to definidos
                $originals = $samples
                    ->filter(fn($s) => $s->from_depth !== null && $s->to_depth !== null)
                    ->sortBy(fn($s) => (float) $s->from_depth)
                    ->values();

                // Obtener validaciones de gaps existentes para este barreno y profundidad inicial
                $barrenoModel = \App\Models\DrillHole::find($barrenoId);
                $startDepth = (float) ($barrenoModel?->start_depth ?? 0.0);
                $existingGapValidations = \App\Models\DrillHoleGapValidation::where('barreno_id', $barrenoId)->get();
                $unvalidatedGapsToNotify = [];

                $overlapErrors = [];
                $gapWarnings   = [];
                $previousTo    = $startDepth;
                $previousSampleId = null;

                foreach ($originals as $sample) {
                    $from = (float) $sample->from_depth;
                    $to   = (float) $sample->to_depth;

                    if ($previousTo !== null) {
                        $diff = round($from - $previousTo, 3);

                        if ($from < $previousTo) {
                            // Traslape
                            $overlapErrors[$sample->id] = $previousSampleId !== null
                                ? "Traslape: FROM ({$from}) < TO anterior ({$previousTo})."
                                : "Traslape: FROM ({$from}) menor a la profundidad inicial del barreno ({$previousTo}).";
                        } elseif ($diff > 0.011) {
                            // Verificar si este tramo (de $previousTo a $from) ya está cubierto por validaciones de gap
                            $isValidated = $existingGapValidations->contains(function ($gv) use ($previousTo, $from) {
                                return ((float)$gv->from_depth <= $previousTo + 0.01) && ((float)$gv->to_depth >= $from - 0.01);
                            });

                            if (!$isValidated) {
                                $gapPrefix = $previousSampleId === null ? 'GAP inicial' : 'GAP';
                                $gapWarnings[$sample->id] = "{$gapPrefix} de {$diff} m sin validar (de {$previousTo}m a {$from}m). Un usuario autorizado (Geología, Supervisión o Administración) debe validar la razón de no muestreo en Barrenos.";
                                $unvalidatedGapsToNotify[] = [
                                    'barreno_id' => $barrenoId,
                                    'from'       => $previousTo,
                                    'to'         => $from,
                                    'diff'       => $diff,
                                ];
                            }
                        }
                    }
                    $previousTo       = max($previousTo ?? 0, $to);
                    $previousSampleId = $sample->id;
                }

                // Notificar a roles de gestión y al/los usuario(s) que cargaron las muestras sobre gaps sin validar
                if (!empty($unvalidatedGapsToNotify)) {
                    $sampleUserIds = $samples->pluck('user_id')->filter()->unique()->values()->all();

                    $notifiableUsers = \App\Models\User::where(function ($query) use ($sampleUserIds) {
                        $query->whereHas('roles', function ($q) {
                            $q->whereIn('name', ['super_admin', 'Admin CoreFlow', 'Supervisor Coreshack']);
                        })
                        ->orWhere('id', 1);

                        if (!empty($sampleUserIds)) {
                            $query->orWhereIn('id', $sampleUserIds);
                        }
                    })->get()->unique('id');

                    if ($notifiableUsers->isEmpty()) {
                        $notifiableUsers = \App\Models\User::all();
                    }

                    $barrenoModel = \App\Models\DrillHole::find($barrenoId);
                    $barrenoName  = $barrenoModel?->nombre_barreno ?? 'ID ' . $barrenoId;

                    foreach ($unvalidatedGapsToNotify as $gInfo) {
                        \Illuminate\Support\Facades\Notification::send(
                            $notifiableUsers,
                            new \App\Notifications\GapValidationRequiredNotification(
                                $barrenoName,
                                (float) $gInfo['from'],
                                (float) $gInfo['to'],
                                (float) $gInfo['diff']
                            )
                        );
                    }
                }

                // Precargar configuración de pesos y catálogos de unicidad en bloque (evita N+1 en barrenos de 750+ muestras)
                $settings = \App\Models\SampleSetting::getSettings();
                $minSampleWeight = (float) ($settings->min_sample_weight ?? 0.50);
                $maxSampleWeight = (float) ($settings->max_sample_weight ?? 15.00);

                $draftIds = $samples->pluck('id')->filter()->values()->all();

                $barrenoSampleNumbers = $samples->pluck('sample_number')
                    ->filter(fn($n) => !empty($n))
                    ->unique()
                    ->values()
                    ->all();

                $proyectoIds = $samples->pluck('proyecto_id')->filter()->unique()->values()->all();
                $officialByProyecto   = [];
                $historicalByProyecto = [];
                $otherDraftsByProyecto = [];

                if (!empty($barrenoSampleNumbers) && !empty($proyectoIds)) {
                    foreach ($proyectoIds as $pId) {
                        $officialMatches = [];
                        $historicalMatches = [];
                        $otherDraftMatches = collect();

                        foreach (array_chunk($barrenoSampleNumbers, 500) as $chunkNums) {
                            $off = DrillHoleSample::where('proyecto_id', $pId)
                                ->when(!empty($draftIds), fn ($q) => $q->whereNotIn('id', $draftIds))
                                ->where(function ($q) {
                                    $q->where('status', 'official')
                                      ->orWhere('capture_source', 'manual');
                                })
                                ->whereIn('sample_number', $chunkNums)
                                ->pluck('sample_number')
                                ->all();
                            foreach ($off as $num) {
                                $officialMatches[$num] = true;
                            }

                            $hist = \App\Models\HistoricalSample::whereIn('sample_number', $chunkNums)
                                ->where(function ($q) use ($pId) {
                                    $q->where('proyecto_id', $pId)
                                      ->orWhereNull('proyecto_id');
                                })
                                ->pluck('sample_number')
                                ->all();
                            foreach ($hist as $num) {
                                $historicalMatches[$num] = true;
                            }

                            $draftsChunk = DrillHoleSample::where('status', 'draft')
                                ->where('capture_source', 'import')
                                ->where('proyecto_id', $pId)
                                ->where('barreno_id', '!=', $barrenoId)
                                ->whereIn('sample_number', $chunkNums)
                                ->with(['user', 'barreno'])
                                ->get();
                            foreach ($draftsChunk as $dSample) {
                                if (!$otherDraftMatches->has($dSample->sample_number)) {
                                    $otherDraftMatches->put($dSample->sample_number, $dSample);
                                }
                            }
                        }

                        $officialByProyecto[$pId]    = $officialMatches;
                        $historicalByProyecto[$pId]  = $historicalMatches;
                        $otherDraftsByProyecto[$pId] = $otherDraftMatches;
                    }
                }

                // Validar cada muestra del barreno
                foreach ($samples as $sample) {
                    $errors = [];
                    $isControl = strtoupper(trim((string) $sample->sample_type)) === 'CONTROL';

                    // Regla a: Traslape entre intervalos
                    if (isset($overlapErrors[$sample->id])) {
                        $errors[] = $overlapErrors[$sample->id];
                    }

                    // Advertencia: GAP / Hueco entre intervalos consecutivos
                    if (isset($gapWarnings[$sample->id])) {
                        $errors[] = $gapWarnings[$sample->id];
                    }

                    // Regla b: TO - FROM debe coincidir con length (solo originales)
                    if (!$isControl &&
                        $sample->from_depth !== null &&
                        $sample->to_depth   !== null &&
                        $sample->length     !== null
                    ) {
                        $calculated = round((float) $sample->to_depth - (float) $sample->from_depth, 3);
                        $stored     = round((float) $sample->length, 3);
                        if (abs($calculated - $stored) > 0.011) {
                            $errors[] = "TO - FROM ({$calculated}) no coincide con la Longitud ({$stored}).";
                        }
                    }

                    // Regla: sample_length (recuperación) no puede ser mayor a length
                    if (!$isControl &&
                        $sample->sample_length !== null &&
                        $sample->length        !== null &&
                        (float) $sample->sample_length > ((float) $sample->length + 0.001)
                    ) {
                        $errors[] = "Recuperación ({$sample->sample_length}) no puede ser mayor a la Longitud ({$sample->length}).";
                    }

                    // Regla: baja recuperación (sample_length < length) requiere comentarios no vacíos
                    if (!$isControl && \App\Models\DrillHoleSample::isLowRecovery(
                        $sample->length        !== null ? (float) $sample->length : null,
                        $sample->sample_length !== null ? (float) $sample->sample_length : null
                    )) {
                        if (trim((string) $sample->comentarios) === '') {
                            $errors[] = "Baja recuperación detectada (Recuperación {$sample->sample_length} < Longitud {$sample->length}): el campo Comentarios no puede estar vacío.";
                        }
                    }

                    // Regla c: Si sample_type == 'O', from_depth y to_depth son obligatorios
                    if (strtoupper(trim((string) $sample->sample_type)) === 'O') {
                        if ($sample->from_depth === null || $sample->to_depth === null) {
                            $errors[] = 'Para muestras tipo "O", FROM y TO son obligatorios.';
                        }
                        if ($sample->from_depth !== null && $sample->to_depth !== null &&
                            (float) $sample->from_depth >= (float) $sample->to_depth) {
                            $errors[] = 'FROM debe ser menor que TO.';
                        }
                    }

                    // Regla d: Si sample_type == 'CONTROL', control_type no debe estar vacío
                    if ($isControl && empty($sample->control_type)) {
                        $errors[] = 'Para muestras de Control, el Tipo de Control no debe estar vacío.';
                    }

                    // Regla f: weight no vacío y dentro de límites configurados (solo originales)
                    if (!$isControl) {
                        if ($sample->weight === null) {
                            $errors[] = 'El peso (Weight) está vacío.';
                        } else {
                            $w = (float) $sample->weight;

                            if ($w < $minSampleWeight) {
                                $errors[] = "El peso ({$w} kg) es inferior al mínimo permitido ({$minSampleWeight} kg).";
                            } elseif ($w > $maxSampleWeight) {
                                $errors[] = "El peso ({$w} kg) excede el máximo permitido ({$maxSampleWeight} kg).";
                            }
                        }
                    }

                    // Regla g: sample_number no vacío, sin espacios y único dentro del lote
                    if (empty($sample->sample_number)) {
                        $errors[] = 'El número de muestra está vacío.';
                    } else {
                        if (DrillHoleSample::containsWhitespace((string) $sample->sample_number)) {
                            $errors[] = DrillHoleSample::SAMPLE_NUMBER_NO_SPACES_MESSAGE;
                        }
                        if (
                            isset($sampleNumberCounts[$sample->sample_number]) &&
                            $sampleNumberCounts[$sample->sample_number] > 1
                        ) {
                            $errors[] = 'Número de muestra duplicado en el archivo importado.';
                        }
                    }

                    // Regla h: sample_number único en registros ya oficiales del proyecto y en el histórico
                    if (!empty($sample->sample_number) && $sample->proyecto_id) {
                        $pId   = $sample->proyecto_id;
                        $sNum  = $sample->sample_number;

                        if (!empty($officialByProyecto[$pId][$sNum])) {
                            $errors[] = 'El número de muestra ya existe en registros oficiales o manuales de este proyecto.';
                        }

                        if (!empty($historicalByProyecto[$pId][$sNum])) {
                            $errors[] = 'El número de muestra ya existe en el registro histórico de muestras.';
                        }

                        $existsInOtherDraft = isset($otherDraftsByProyecto[$pId])
                            ? $otherDraftsByProyecto[$pId]->get($sNum)
                            : null;

                        if ($existsInOtherDraft) {
                            $uploaderName = $existsInOtherDraft->user?->name ?? 'otro usuario';
                            $otherHole    = $existsInOtherDraft->barreno?->nombre_barreno ?? 'otro barreno';
                            $errors[]     = "Conflicto de folio: Esta muestra ya está en borrador en {$otherHole} (cargado por {$uploaderName}).";
                        }
                    }

                    // Guardar errores (null = sin errores = válido) solo si hubo cambio real
                    $newErrors = count($errors) > 0 ? $errors : null;
                    if ($sample->errors !== $newErrors) {
                        $sample->errors = $newErrors;
                        DrillHoleSample::withoutEvents(fn () => $sample->save());
                    }
                }
            }
        });
    }
}

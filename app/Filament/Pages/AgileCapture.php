<?php

namespace App\Filament\Pages;

use App\Models\DrillHole;
use App\Models\DrillHoleGapValidation;
use App\Models\DrillHoleSample;
use App\Models\Proyecto;
use App\Models\SampleSetting;
use App\Models\Sede;
use App\Models\StandardSample;
use App\Models\User;
use App\Models\WorkOrder;
use App\Observers\DrillHoleSampleObserver;
use App\Services\SampleValidationService;
use Filament\Actions\BulkAction;
use Filament\Actions\Action as TableAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\Width;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\TextInputColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Livewire\Attributes\On;
use App\Filament\Actions\QcPhotosAction;

class AgileCapture extends Page implements HasForms, HasTable
{
    use InteractsWithForms, InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-bolt';
    protected static ?string $navigationLabel = 'Captura Ágil';
    protected static ?string $title = 'Módulo de Captura Ágil';
    protected static string|\UnitEnum|null $navigationGroup = 'Muestreo';
    protected static ?int $navigationSort = 1;
    protected string $view = 'filament.pages.agile-capture';

    public function getMaxContentWidth(): Width | string | null
    {
        return Width::Full;
    }

    public static function canAccess(): bool
    {
        $user = auth()->user();
        if (!$user) return false;
        return $user->hasRole(['super_admin', 'Admin CoreFlow', 'Supervisor CoreS', 'Geologo', 'Coreshack'])
            || $user->can('View:AgileCapture');
    }

    /**
     * Determina si el usuario autenticado tiene exclusivamente el perfil operativo Coreshack.
     * Si cuenta con roles de administración, supervisión o geología, no aplica la restricción.
     */
    public static function isCoreshackUser(): bool
    {
        $user = auth()->user();
        if (!$user) {
            return false;
        }

        if ($user->hasAnyRole(['super_admin', 'Admin CoreFlow', 'Supervisor Coreshack', 'Supervisor CoreS', 'Geologo'])) {
            return false;
        }

        return $user->hasRole('Coreshack');
    }

    /**
     * Determina si un registro corresponde a una muestra de control (QA/QC).
     */
    protected static function isControlRecord(?DrillHoleSample $record): bool
    {
        return $record !== null && strtoupper(trim((string) $record->sample_type)) === 'CONTROL';
    }

    /**
     * Determina si el tipo de control representa un Estándar (CRM).
     */
    protected static function isStandardControlType(?string $controlType): bool
    {
        $val = strtoupper(trim((string) $controlType));

        return str_contains($val, 'STAND')
            || str_starts_with($val, 'STD-')
            || $val === 'STD'
            || $val === 'ESTANDAR'
            || $val === 'ESTÁNDAR';
    }

    /**
     * Determina si el usuario puede guardar muestras editadas aunque exista traslape de intervalos.
     */
    public static function canSaveWithIntervalOverlap(): bool
    {
        $user = auth()->user();
        if (!$user) {
            return false;
        }

        return $user->hasRole('super_admin')
            || $user->can('SaveWithIntervalOverlap:DrillHoleSample');
    }

    // Estado Paso 1
    public $searchBarreno = '';
    public ?int $selectedBarrenoId = null;
    public ?DrillHole $barreno = null;
    public bool $isLoadingBarreno = false;
    public ?int $selectedGeologistId = null;

    /**
     * Obtiene la lista de coincidencias en tiempo real mientras el usuario escribe.
     */
    public function getBarrenoSuggestionsProperty(): Collection
    {
        $term = trim((string) $this->searchBarreno);
        if (mb_strlen($term) < 1) {
            return collect();
        }

        return DrillHole::query()
            ->with(['sede:id,name', 'proyecto:id,nombre'])
            ->withCount('drillHoleSamples')
            ->where('nombre_barreno', 'like', "%{$term}%")
            ->orderByRaw("CASE WHEN nombre_barreno = ? THEN 0 WHEN nombre_barreno LIKE ? THEN 1 WHEN nombre_barreno LIKE ? THEN 2 ELSE 3 END", [$term, "{$term}%", "%{$term}%"])
            ->orderBy('nombre_barreno', 'asc')
            ->limit(10)
            ->get();
    }

    /**
     * Selecciona un barreno directamente por su ID (desde el dropdown de sugerencias).
     */
    public function selectBarrenoById(int $id): void
    {
        $this->isLoadingBarreno = true;
        $barreno = DrillHole::find($id);

        if (!$barreno) {
            $this->isLoadingBarreno = false;
            return;
        }

        $this->barreno = $barreno;
        $this->searchBarreno = $barreno->nombre_barreno;
        $this->loadSelectedBarrenoData();
    }

    /**
     * Busca y selecciona el barreno ingresado en el input.
     */
    public function selectBarreno(): void
    {
        $this->isLoadingBarreno = true;
        $term = trim((string) $this->searchBarreno);

        if (!empty($term)) {
            $this->barreno = DrillHole::where('nombre_barreno', $term)->first();

            if (!$this->barreno) {
                // Si no coincide exacto, pero hay una coincidencia única que inicia con el término
                $prefixMatches = DrillHole::where('nombre_barreno', 'like', "{$term}%")->get();
                if ($prefixMatches->count() === 1) {
                    $this->barreno = $prefixMatches->first();
                    $this->searchBarreno = $this->barreno->nombre_barreno;
                } else {
                    Notification::make()
                        ->title('Barreno no encontrado')
                        ->body("No se encontró ningún barreno con el nombre \"{$term}\".")
                        ->danger()
                        ->actions([
                            \Filament\Actions\Action::make('crear')
                                ->label("Crear Barreno \"{$term}\"")
                                ->url(\App\Filament\Resources\DrillHoles\DrillHoleResource::getUrl('create', ['nombre_barreno' => $term]))
                                ->button(),
                        ])
                        ->send();

                    $this->isLoadingBarreno = false;
                    return;
                }
            }

            $this->loadSelectedBarrenoData();
        }

        $this->isLoadingBarreno = false;
    }

    /**
     * Limpia la selección actual del barreno para buscar otro.
     */
    public function clearBarreno(): void
    {
        $this->searchBarreno = '';
        $this->selectedBarrenoId = null;
        $this->barreno = null;
        $this->isLoadingBarreno = false;
        $this->cachedBarrenoMetrics = null;
        $this->cachedIntervalIssues = null;
        $this->flushCachedTableRecords();
        $this->resetPage();
        $this->dispatch('barreno-cleared');
    }

    /**
     * Calcula de manera robusta el siguiente número correlativo de muestra para un barreno.
     * Busca la muestra con el correlativo/secuencia numérica más alto dentro del barreno,
     * incrementa dicho número preservando prefijos y relleno con ceros a la izquierda,
     * y garantiza que no colisione con muestras ya registradas en el proyecto.
     */
    protected function calculateNextSampleNumber(?int $barrenoId, ?int $proyectoId = null): string
    {
        if (!$barrenoId) {
            return '';
        }

        $samples = DrillHoleSample::where('barreno_id', $barrenoId)
            ->whereNotNull('sample_number')
            ->where('sample_number', '!=', '')
            ->get(['id', 'sample_number']);

        if ($samples->isEmpty()) {
            return '';
        }

        // Ordenamiento natural por el sufijo numérico más alto
        $highestSample = $samples->sortByDesc(function ($s) {
            $num = trim((string) $s->sample_number);
            if (preg_match('/(\d+)$/', $num, $matches)) {
                return (int) $matches[1];
            }
            return 0;
        })->first();

        if (!$highestSample) {
            return '';
        }

        $rawNumber = DrillHoleSample::stripWhitespace((string) $highestSample->sample_number);
        if ($rawNumber === '') {
            return '';
        }

        // Incrementar respetando prefijo y ceros a la izquierda
        if (preg_match('/^(.*?)(\d+)$/', $rawNumber, $matches)) {
            $prefix = $matches[1];
            $digits = $matches[2];
            $padLen = strlen($digits);
            $nextVal = (int) $digits + 1;
            $candidate = $prefix . str_pad((string) $nextVal, $padLen, '0', STR_PAD_LEFT);
        } else {
            $candidate = $rawNumber . '1';
        }

        // Prevenir colisión si el número ya existe en el proyecto o en el histórico
        if ($proyectoId) {
            $existingProjectNumbers = DrillHoleSample::where('proyecto_id', $proyectoId)
                ->pluck('sample_number')
                ->map(fn($n) => trim((string) $n))
                ->flip();

            $existingHistNumbers = \App\Models\HistoricalSample::where(function ($q) use ($proyectoId) {
                    $q->where('proyecto_id', $proyectoId)
                      ->orWhereNull('proyecto_id');
                })
                ->pluck('sample_number')
                ->map(fn($n) => trim((string) $n))
                ->flip();

            while (isset($existingProjectNumbers[$candidate]) || isset($existingHistNumbers[$candidate])) {
                if (preg_match('/^(.*?)(\d+)$/', $candidate, $matches)) {
                    $prefix = $matches[1];
                    $digits = $matches[2];
                    $padLen = strlen($digits);
                    $nextVal = (int) $digits + 1;
                    $candidate = $prefix . str_pad((string) $nextVal, $padLen, '0', STR_PAD_LEFT);
                } else {
                    $candidate .= '1';
                }
            }
        }

        return $candidate;
    }

    /**
     * Carga las métricas, intervalos y estado de captura del barreno seleccionado.
     */
    protected function loadSelectedBarrenoData(): void
    {
        $this->selectedBarrenoId = $this->barreno->id;

        $lastSample = DrillHoleSample::where('barreno_id', $this->barreno->id)
            ->whereNotNull('to_depth')
            ->orderBy('to_depth', 'desc')
            ->first() ?? DrillHoleSample::where('barreno_id', $this->barreno->id)
            ->orderBy('id', 'desc')
            ->first();

        $lastOriginalSample = DrillHoleSample::where('barreno_id', $this->barreno->id)
            ->where('sample_type', 'O')
            ->whereNotNull('to_depth')
            ->orderBy('to_depth', 'desc')
            ->first();

        $existingIntervals = DrillHoleSample::where('barreno_id', $this->barreno->id)
            ->where('sample_type', 'O')
            ->whereNotNull('from_depth')
            ->whereNotNull('to_depth')
            ->get(['from_depth', 'to_depth'])
            ->toArray();

        $existingSampleNumbers = DrillHoleSample::where('proyecto_id', $this->barreno->proyecto_id)
            ->pluck('sample_number')
            ->map(fn($n) => trim((string) $n))
            ->toArray();

        $existingHistNumbers = \App\Models\HistoricalSample::where(function ($q) {
                $q->where('proyecto_id', $this->barreno->proyecto_id)
                  ->orWhereNull('proyecto_id');
            })
            ->pluck('sample_number')
            ->map(fn($n) => trim((string) $n))
            ->toArray();

        $combinedSampleNumbers = array_values(array_unique(array_filter(array_merge($existingSampleNumbers, $existingHistNumbers))));

        $nextSampleNumber = $this->calculateNextSampleNumber($this->barreno->id, $this->barreno->proyecto_id);

        $lastGeologistId = DrillHoleSample::where('barreno_id', $this->barreno->id)
            ->whereNotNull('geologist_id')
            ->orderBy('id', 'desc')
            ->value('geologist_id');

        if ($lastGeologistId) {
            $this->selectedGeologistId = (int) $lastGeologistId;
        }

        // Emitimos evento para que Alpine.js reaccione e inicie el batch
        $this->dispatch('barreno-selected', [
            'selectedBarrenoId' => $this->barreno->id,
            'nextSampleNumber' => $nextSampleNumber,
            'fromDepth' => $lastOriginalSample ? $lastOriginalSample->to_depth : 0,
            'proyectoId' => $this->barreno->proyecto_id,
            'geologistId' => $this->selectedGeologistId,
            'sampledAt' => $lastSample && $lastSample->sampled_at
                ? $lastSample->sampled_at->format('Y-m-d H:i:s')
                : now()->format('Y-m-d H:i:s'),
            'existingIntervals' => $existingIntervals,
            'existingSampleNumbers' => $combinedSampleNumbers,
            'maxDepth' => $this->barreno->max_depth,
        ]);

        $this->isLoadingBarreno = false;

        // Invalidar cache de métricas y de la tabla
        $this->cachedBarrenoMetrics = null;
        $this->cachedIntervalIssues = null;
        $this->flushCachedTableRecords();
        $this->resetPage();
    }

    public function getProyectosOptionsProperty()
    {
        $user = auth()->user();
        if ($user->hasAnyRole(['super_admin', 'supervisor'])) {
            return Proyecto::select('id', 'nombre')->get();
        }
        return Proyecto::where('sede_id', $user->sede_id)->select('id', 'nombre')->get();
    }

    public function getGeologosOptionsProperty()
    {
        return User::query()
            ->where('is_active', true)
            ->whereNotNull('code')
            ->where('code', '!=', '')
            ->whereHas('roles', fn ($q) => $q->where('name', 'Geologo'))
            ->orderBy('name')
            ->get(['id', 'code', 'name']);
    }

    public function getEstandaresOptionsProperty()
    {
        return StandardSample::where('status', true)->select('id', 'standard_name')->get();
    }

    public function getMuestrasOriginalesOptionsProperty()
    {
        if (!$this->selectedBarrenoId)
            return collect([]);
        return DrillHoleSample::where('barreno_id', $this->selectedBarrenoId)
            ->where('sample_type', 'O')
            ->select('id', 'sample_number')
            ->get();
    }

    /**
     * Devuelve el label de blanco apropiado según la sede del usuario autenticado.
     * Media Luna → BLANK-ML, cualquier otra sede → BLANK
     */
    public function getBlankLabelProperty(): string
    {
        $sede = auth()->user()->sede;
        if ($sede && str_contains(strtolower($sede->name), 'media luna')) {
            return 'BLANK-ML';
        }
        return 'BLANK';
    }

    public function saveBatch($samplesData)
    {
        $errors = [];
        $savedCount = 0;
        $maxDepth = $this->barreno?->max_depth;

        // Intervalos para validar traslape (base de datos y lote actual)
        $existingIntervals = \App\Models\DrillHoleSample::where('barreno_id', $this->selectedBarrenoId)
            ->where('sample_type', 'O')
            ->whereNotNull('from_depth')
            ->whereNotNull('to_depth')
            ->get(['from_depth', 'to_depth']);

        foreach ($samplesData as $index => $data) {
            $isControl = ($data['sample_type'] ?? 'O') === 'Control';

            // 1. Validaciones de obligatoriedad (no vacíos)
            if (empty($data['geologist_id'])) {
                $errors[] = "Fila " . ($index + 1) . ": El Geólogo responsable es requerido para guardar el lote.";
                continue;
            }
            if (empty($data['proyecto_id'])) {
                $errors[] = "Fila " . ($index + 1) . ": El Proyecto es requerido.";
                continue;
            }
            $rawSampleNumber = (string) ($data['sample_number'] ?? '');
            if (trim($rawSampleNumber) === '') {
                $errors[] = "Fila " . ($index + 1) . ": El Número de Muestra es requerido.";
                continue;
            }
            if (DrillHoleSample::containsWhitespace($rawSampleNumber)) {
                $errors[] = "Fila " . ($index + 1) . ": El Número de Muestra (\"{$rawSampleNumber}\") no puede contener espacios.";
                continue;
            }
            $data['sample_number'] = $rawSampleNumber;
            if (empty($data['sampled_at']) || trim((string)$data['sampled_at']) === '') {
                $errors[] = "Fila " . ($index + 1) . ": La Fecha es requerida.";
                continue;
            }

            if ($isControl) {
                if (empty($data['control_type']) || trim((string)$data['control_type']) === '') {
                    $errors[] = "Fila " . ($index + 1) . ": El Tipo de Control es requerido.";
                    continue;
                }
                if ($data['control_type'] === 'Standard' && empty($data['standard_sample_id'])) {
                    $errors[] = "Fila " . ($index + 1) . ": El Estándar de Referencia es requerido.";
                    continue;
                }
                if ($data['control_type'] === 'Duplicate' && empty($data['duplicate_sample_id'])) {
                    $errors[] = "Fila " . ($index + 1) . ": La Muestra Original duplicada es requerida.";
                    continue;
                }
                $maxWeight = (float) (\App\Models\SampleSetting::getSettings()->max_sample_weight ?? 15.00);

                if (isset($data['weight']) && trim((string)$data['weight']) !== '') {
                    $wVal = (float) $data['weight'];
                    if ($wVal <= 0 || $wVal > $maxWeight) {
                        $errors[] = "Fila " . ($index + 1) . ": El Peso ({$wVal} kg) debe ser mayor a 0 kg y no superar {$maxWeight} kg.";
                        continue;
                    }
                }
            } else {
                // Original: from, to, sample_length son requeridos (peso es opcional)
                if (!isset($data['from_depth']) || trim((string)$data['from_depth']) === '') {
                    $errors[] = "Fila " . ($index + 1) . ": El valor 'Desde (FROM)' es requerido para muestras originales.";
                    continue;
                }
                if (!isset($data['to_depth']) || trim((string)$data['to_depth']) === '') {
                    $errors[] = "Fila " . ($index + 1) . ": El valor 'Hasta (TO)' es requerido para muestras originales.";
                    continue;
                }
                if (!isset($data['sample_length']) || trim((string)$data['sample_length']) === '') {
                    $errors[] = "Fila " . ($index + 1) . ": La recuperación (Sample Length) es requerida para muestras originales.";
                    continue;
                }
                if (isset($data['weight']) && trim((string)$data['weight']) !== '') {
                    $wVal = (float) $data['weight'];
                    $minWeight = (float) (\App\Models\SampleSetting::getSettings()->min_sample_weight ?? 0.50);
                    $maxWeight = (float) (\App\Models\SampleSetting::getSettings()->max_sample_weight ?? 15.00);
                    if ($wVal < $minWeight || $wVal > $maxWeight) {
                        $errors[] = "Fila " . ($index + 1) . ": El Peso ({$wVal} kg) debe estar entre {$minWeight} kg y {$maxWeight} kg.";
                        continue;
                    }
                }
            }

            // Validar duplicado en el mismo lote (insensible a mayúsculas/minúsculas y espacios)
            $duplicateInBatch = false;
            $currentNumUpper = mb_strtoupper($data['sample_number']);
            foreach ($samplesData as $checkIndex => $checkData) {
                $otherNumUpper = mb_strtoupper(trim((string)($checkData['sample_number'] ?? '')));
                if ($checkIndex !== $index && $otherNumUpper === $currentNumUpper && $currentNumUpper !== '') {
                    $duplicateInBatch = true;
                    break;
                }
            }
            if ($duplicateInBatch) {
                $errors[] = "Fila " . ($index + 1) . ": Número de muestra duplicado en el lote ({$data['sample_number']}).";
                continue;
            }

            // Validar duplicado en el proyecto
            $exists = DrillHoleSample::where('proyecto_id', $data['proyecto_id'])
                ->where('sample_number', $data['sample_number'])
                ->exists();

            if ($exists) {
                $errors[] = "Fila " . ($index + 1) . ": Ya existe la muestra \"{$data['sample_number']}\".";
                continue;
            }

            // Validar duplicado en muestras históricas
            $existsHistorical = \App\Models\HistoricalSample::where('sample_number', $data['sample_number'])
                ->where(function ($q) use ($data) {
                    $q->where('proyecto_id', $data['proyecto_id'])
                      ->orWhereNull('proyecto_id');
                })
                ->exists();

            if ($existsHistorical) {
                $errors[] = "Fila " . ($index + 1) . ": La muestra \"{$data['sample_number']}\" ya existe en el registro histórico.";
                continue;
            }

            $data['barreno_id'] = $this->selectedBarrenoId;
            $data['user_id'] = auth()->id();
            $data['geologist_id'] = (int) $data['geologist_id'];
            $data['capture_source'] = 'manual';
            $data['qr_token'] = (string) Str::uuid();

            // Limpiar ID generado por Alpine.js
            unset($data['id']);

            // Convertir strings vacíos a null para campos opcionales
            foreach (['standard_sample_id', 'duplicate_sample_id', 'weight', 'sample_length', 'comentarios', 'from_depth', 'to_depth'] as $field) {
                if (isset($data[$field]) && trim((string)$data[$field]) === '') {
                    $data[$field] = null;
                }
            }

            // Si es Control, forzar intervalos a null
            if ($isControl) {
                $data['from_depth'] = null;
                $data['to_depth'] = null;
                $data['length'] = null;
                $data['sample_length'] = null;

                // Limpiar campos dependiendo del tipo de control
                if (($data['control_type'] ?? '') !== 'Standard') {
                    $data['standard_sample_id'] = null;
                }
                if (($data['control_type'] ?? '') !== 'Duplicate') {
                    $data['duplicate_sample_id'] = null;
                }

                // Core Size solo permitido para Duplicados; Blancos y Estándares no deben tener Core Size
                $ctrl = strtoupper(trim((string)($data['control_type'] ?? '')));
                if (!str_contains($ctrl, 'DUP') && empty($data['duplicate_sample_id'])) {
                    $data['core_size'] = null;
                }
            } else {
                // Si es Original, forzar controles a null
                $data['control_type'] = null;
                $data['standard_sample_id'] = null;
                $data['duplicate_sample_id'] = null;

                $fd = (float) $data['from_depth'];
                $td = (float) $data['to_depth'];
                $data['length'] = round($td - $fd, 2);

                if ($fd >= $td) {
                    $errors[] = "Fila " . ($index + 1) . ": El valor Desde ({$fd}) debe ser menor que Hasta ({$td}).";
                    continue;
                }

                // Validación de profundidad máxima (max_depth)
                if ($maxDepth !== null && $maxDepth > 0) {
                    if ($fd > $maxDepth) {
                        $errors[] = "Fila " . ($index + 1) . ": El valor Desde ({$fd}m) no puede superar la profundidad máxima del barreno ({$maxDepth}m).";
                        continue;
                    }
                    if ($td > $maxDepth) {
                        $errors[] = "Fila " . ($index + 1) . ": El valor Hasta ({$td}m) no puede superar la profundidad máxima del barreno ({$maxDepth}m).";
                        continue;
                    }
                }

                // Validar Recuperación vs Longitud
                if (isset($data['sample_length']) && (float) $data['sample_length'] > $data['length']) {
                    $errors[] = "Fila " . ($index + 1) . ": Recuperación mayor a la longitud.";
                    continue;
                }

                // Baja recuperación (sample_length < length): comentarios obligatorio
                if (
                    isset($data['sample_length']) &&
                    DrillHoleSample::isLowRecovery((float) $data['length'], (float) $data['sample_length'])
                ) {
                    if (empty($data['comentarios']) || trim((string) $data['comentarios']) === '') {
                        $errors[] = "Fila " . ($index + 1) . ": Baja recuperación detectada (Recuperación < Longitud). El campo Comentarios no puede estar vacío (ej. 'baja recuperacion').";
                        continue;
                    }
                }

                // Validar Traslape Backend
                $hasOverlap = false;
                foreach ($existingIntervals as $existing) {
                    if (max($fd, (float) $existing->from_depth) < min($td, (float) $existing->to_depth)) {
                        $hasOverlap = true;
                        break;
                    }
                }

                if ($hasOverlap) {
                    $errors[] = "Fila " . ($index + 1) . ": Traslape detectado en intervalos.";
                    continue;
                }

                // Añadir al pool de intervalos si es válido
                $existingIntervals->push((object) ['from_depth' => $fd, 'to_depth' => $td]);
            }

            $preparedPayloads[] = $data;
        }

        if (count($errors) > 0) {
            $errorMsg = implode('<br>', $errors);
            \Filament\Notifications\Notification::make()
                ->title('Errores en el lote')
                ->body($errorMsg)
                ->danger()
                ->persistent()
                ->send();
            return;
        }

        try {
            DB::transaction(function () use ($preparedPayloads, &$savedCount) {
                WorkOrder::withoutSampleQuantitySync(function () use ($preparedPayloads, &$savedCount) {
                    foreach ($preparedPayloads as $payload) {
                        DrillHoleSample::create($payload);
                        $savedCount++;
                    }
                });

                WorkOrder::syncSamplesQuantity(array_column($preparedPayloads, 'work_order_id'));
            });
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('[AgileCapture::saveBatch] Error transaccional al guardar lote: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            $isDuplicateViolation = str_contains($e->getMessage(), '1062') || (string)$e->getCode() === '23000';
            $errorMsg = $isDuplicateViolation
                ? 'Colisión de número de muestra en la base de datos. Verifique que no se hayan registrado duplicados concurrentemente.'
                : 'Ocurrió un error inesperado al guardar el lote: ' . $e->getMessage();

            \Filament\Notifications\Notification::make()
                ->title('Error al guardar el lote')
                ->body($errorMsg)
                ->danger()
                ->persistent()
                ->send();
            return;
        }

        if ($savedCount > 0) {
            $this->cachedBarrenoMetrics = null;
            $this->cachedIntervalIssues = null;
            $this->flushCachedTableRecords();
            $this->resetPage();

            $qcCountInBatch = collect($samplesData)->filter(function ($d) {
                $type = $d['sample_type'] ?? 'O';
                $cType = $d['control_type'] ?? '';
                return $type === 'Control' && in_array($cType, ['Standard', 'Blank', 'BLANK', 'BLANK-ML', 'BLANK-SN']);
            })->count();

            $notificationBody = "Se han guardado {$savedCount} muestras correctamente.";
            if ($qcCountInBatch > 0) {
                $notificationBody .= " Se incluyeron {$qcCountInBatch} muestra(s) de control (estándar/blanco). Recuerda cargar sus 2 fotografías obligatorias.";
            }

            \Filament\Notifications\Notification::make()
                ->title('Lote guardado')
                ->body($notificationBody)
                ->success()
                ->send();

            $lastSample = DrillHoleSample::where('barreno_id', $this->selectedBarrenoId)
                ->whereNotNull('to_depth')
                ->orderBy('to_depth', 'desc')
                ->first() ?? DrillHoleSample::where('barreno_id', $this->selectedBarrenoId)
                ->orderBy('id', 'desc')
                ->first();

            $lastOriginalSample = DrillHoleSample::where('barreno_id', $this->selectedBarrenoId)
                ->where('sample_type', 'O')
                ->whereNotNull('to_depth')
                ->orderBy('to_depth', 'desc')
                ->first();

            $existingIntervals = DrillHoleSample::where('barreno_id', $this->selectedBarrenoId)
                ->where('sample_type', 'O')
                ->whereNotNull('from_depth')
                ->whereNotNull('to_depth')
                ->get(['from_depth', 'to_depth'])
                ->toArray();

            $proyectoId = DrillHole::find($this->selectedBarrenoId)?->proyecto_id;
            $existingSampleNumbers = DrillHoleSample::where('proyecto_id', $proyectoId)
                ->pluck('sample_number')
                ->map(fn($n) => trim((string) $n))
                ->toArray();

            $existingHistNumbers = \App\Models\HistoricalSample::where(function ($q) use ($proyectoId) {
                    $q->where('proyecto_id', $proyectoId)
                      ->orWhereNull('proyecto_id');
                })
                ->pluck('sample_number')
                ->map(fn($n) => trim((string) $n))
                ->toArray();

            $combinedSampleNumbers = array_values(array_unique(array_filter(array_merge($existingSampleNumbers, $existingHistNumbers))));

            $nextSampleNumber = $this->calculateNextSampleNumber($this->selectedBarrenoId, $proyectoId);

            $firstGeologistId = collect($preparedPayloads)->pluck('geologist_id')->filter()->first();
            if ($firstGeologistId) {
                $this->selectedGeologistId = (int) $firstGeologistId;
            }

            // Reiniciar el componente alpine
            $this->dispatch('batch-saved', [
                'nextSampleNumber' => $nextSampleNumber,
                'fromDepth' => $lastOriginalSample ? $lastOriginalSample->to_depth : 0,
                'existingIntervals' => $existingIntervals,
                'existingSampleNumbers' => $combinedSampleNumbers,
                'geologistId' => $this->selectedGeologistId,
            ]);
        }
    }

    /**
     * Exporta a Excel (.xlsx) las muestras seleccionadas en la tabla, respetando el orden activo.
     */
    public function exportSamplesToExcel(Collection $records): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $barrenoName = $this->barreno?->nombre_barreno
            ?: ($records->first()?->barreno?->nombre_barreno ?: 'BARRENO');
        $cleanBarrenoName = preg_replace('/[\/\\\\:*?"<>|\x00-\x1F]+/', '_', trim((string) $barrenoName));
        if ($cleanBarrenoName === '' || $cleanBarrenoName === null) {
            $cleanBarrenoName = 'BARRENO';
        }
        $fileName = mb_strtoupper($cleanBarrenoName, 'UTF-8') . '.xlsx';

        $query = DrillHoleSample::query()
            ->whereIn('id', $records->pluck('id'))
            ->orderBy('sample_number', 'asc')
            ->with(['standardSample', 'duplicateSample', 'workOrder', 'barreno', 'user']);

        return response()->streamDownload(function () use ($query) {
            $writer = new \OpenSpout\Writer\XLSX\Writer();
            $writer->openToFile('php://output');

            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([
                'Hole number',
                'From',
                'To',
                'Length',
                'Sample Length',
                'Sample Number',
                'Sample Type',
                'Control Type',
                'Weight',
                'Comments',
                'Core Size',
                'Fecha de muestreo',
                'WO',
                'Code',
            ]));

            $query->chunk(500, function ($samples) use ($writer) {
                foreach ($samples as $s) {
                    $isControl = strtoupper(trim((string) $s->sample_type)) === 'CONTROL';
                    $sampleType = $isControl ? 'Control' : 'Original';

                    if (!$isControl) {
                        $controlType = null;
                    } elseif ($s->standardSample !== null || $s->isStandard()) {
                        $rawStandard = $s->standardSample?->standard_name ?? $s->control_type ?? '';
                        $controlType = preg_replace('/^STD-/i', '', trim((string) $rawStandard));
                    } elseif ($s->duplicateSample !== null || $s->isDuplicate()) {
                        $controlType = $s->duplicateSample
                            ? ('DUP-' . $s->duplicateSample->sample_number)
                            : ($s->control_type ?: 'DUP');
                    } elseif ($s->isBlank()) {
                        $upperBlank = strtoupper(trim((string) $s->control_type));
                        $controlType = str_starts_with($upperBlank, 'BLANK-') ? $upperBlank : 'BLANK-ML';
                    } else {
                        $controlType = $s->control_type;
                    }

                    $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([
                        $s->barreno?->nombre_barreno,
                        $s->from_depth !== null ? (float) $s->from_depth : null,
                        $s->to_depth !== null ? (float) $s->to_depth : null,
                        $s->length !== null ? (float) $s->length : null,
                        $s->sample_length !== null ? (float) $s->sample_length : null,
                        $s->sample_number,
                        $sampleType,
                        $controlType,
                        $s->weight !== null ? (float) $s->weight : null,
                        $s->comentarios,
                        $s->core_size,
                        $s->sampled_at?->format('d/m/Y H:i'),
                        $s->workOrder?->work_order_code,
                        $s->user?->code ?? '—',
                    ]));
                }
            });

            $writer->close();
        }, $fileName, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    public function table(Table $table): Table
    {
        $isCoreshack = static::isCoreshackUser();
        $canEditSentWeight = (bool) auth()->user()?->hasRole(['super_admin', 'Admin CoreFlow']);

        return $table
            ->query(
                fn() => DrillHoleSample::query()
                    ->with(['standardSample', 'duplicateSample', 'workOrder', 'barreno', 'user'])
                    ->withCount('qcPhotos')
                    ->where('barreno_id', $this->selectedBarrenoId ?? -1)
                    ->orderBy('sample_number', 'asc')
            )
            ->columnManager(fn () => !$isCoreshack)
            ->defaultPaginationPageOption(750)
            ->paginationPageOptions([10, 25, 75, 100, 750])
            ->columns([
                TextColumn::make('rowIndex')
                    ->label('#')
                    ->rowIndex()
                    ->sticky(),
                TextColumn::make('sample_number')
                    ->label('Sample Number')
                    ->searchable()
                    ->sortable()
                    ->toggleable(fn () => !$isCoreshack)
                    ->sticky(),
                TextColumn::make('from_depth')
                    ->label('From')
                    ->numeric(2)
                    ->sortable()
                    ->toggleable()
                    ->visible(fn () => !$isCoreshack),
                TextColumn::make('to_depth')
                    ->label('To')
                    ->numeric(2)
                    ->sortable()
                    ->toggleable()
                    ->visible(fn () => !$isCoreshack),
                TextColumn::make('length')
                    ->label('Length')
                    ->numeric(2)
                    ->sortable()
                    ->toggleable()
                    ->visible(fn () => !$isCoreshack),
                TextColumn::make('sample_length')
                    ->label('sample_length')
                    ->numeric(2)
                    ->sortable()
                    ->toggleable(fn () => !$isCoreshack),
                TextColumn::make('sample_type')
                    ->label('Sample Type')
                    ->sortable()
                    ->toggleable()
                    ->visible(fn () => !$isCoreshack),
                TextColumn::make('control_type')
                    ->label('Control Type')
                    ->badge()
                    ->color(function ($state, DrillHoleSample $record) {
                        if (!$state && !$record->standard_sample_id && !$record->duplicate_sample_id) return 'gray';
                        $u = strtoupper((string) $state);
                        if (str_contains($u, 'STAND') || str_starts_with((string)$state, 'STD-') || $record->standard_sample_id) {
                            return 'info';
                        }
                        if (str_contains($u, 'DUP') || $record->duplicate_sample_id) {
                            return 'warning';
                        }
                        return 'gray';
                    })
                    ->formatStateUsing(function ($state, DrillHoleSample $record) {
                        if (($state === 'Standard' || $state === 'Estándar' || $record->standard_sample_id) && $record->standardSample) {
                            return 'STD-' . $record->standardSample->standard_name;
                        }
                        if (str_contains(strtoupper((string)$state), 'DUP') && $record->duplicateSample) {
                            return 'DUP (' . $record->duplicateSample->sample_number . ')';
                        }
                        return $state;
                    })
                    ->sortable()
                    ->toggleable(fn () => !$isCoreshack),
                TextColumn::make('qc_photos_status')
                    ->label('Fotos QC')
                    ->badge()
                    ->state(function (DrillHoleSample $record): string {
                        if (!$record->requiresQcPhotos()) {
                            return '—';
                        }
                        $count = $record->qc_photos_count ?? $record->qcPhotos()->count();
                        return "{$count}/" . DrillHoleSample::QC_PHOTOS_REQUIRED;
                    })
                    ->color(function (DrillHoleSample $record): string {
                        if (!$record->requiresQcPhotos()) {
                            return 'gray';
                        }
                        $count = $record->qc_photos_count ?? $record->qcPhotos()->count();
                        return $count >= DrillHoleSample::QC_PHOTOS_REQUIRED ? 'success' : 'danger';
                    })
                    ->tooltip(function (DrillHoleSample $record): ?string {
                        if (!$record->requiresQcPhotos()) return null;
                        $count = $record->qc_photos_count ?? $record->qcPhotos()->count();
                        return $count >= DrillHoleSample::QC_PHOTOS_REQUIRED ? 'Fotos completas (2/2)' : 'Faltan fotos obligatorias de control';
                    })
                    ->sortable(false)
                    ->toggleable(fn () => !$isCoreshack),
                TextColumn::make('core_size')
                    ->label('Core Size')
                    ->badge()
                    ->color(fn (?string $state): string => DrillHoleSample::coreSizeBadgeColor($state))
                    ->sortable()
                    ->toggleable()
                    ->visible(fn () => !$isCoreshack),
                TextInputColumn::make('weight')
                    ->label('WGHT')
                    ->type('number')
                    ->inputMode('decimal')
                    ->rules(['nullable', 'numeric', 'min:0', 'decimal:0,3'])
                    ->step(0.001)
                    ->disabled(fn (DrillHoleSample $record): bool => !$canEditSentWeight && $record->isSent())
                    ->extraInputAttributes(fn (DrillHoleSample $record): array => static::buildWeightInputAttributes($record))
                    ->afterStateUpdated(function (): void {
                        $this->cachedBarrenoMetrics = null;
                    })
                    ->sortable()
                    ->toggleable(fn () => !$isCoreshack),
                TextColumn::make('sampled_at')
                    ->label('Fecha Muestreo')
                    ->dateTime('d/m/Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn () => !$isCoreshack),
                TextColumn::make('workOrder.work_order_code')
                    ->label('WO')
                    ->sortable()
                    ->toggleable()
                    ->visible(fn () => !$isCoreshack),
                TextColumn::make('user.code')
                    ->label('Code')
                    ->tooltip(fn (DrillHoleSample $record): ?string => $record->user?->name)
                    ->badge()
                    ->color('gray')
                    ->placeholder('—')
                    ->sortable()
                    ->searchable()
                    ->toggleable()
                    ->visible(fn () => !$isCoreshack),
                TextColumn::make('comentarios')
                    ->label('Comentarios')
                    ->limit(40)
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->visible(fn () => !$isCoreshack),
            ])
            ->actions([
                QcPhotosAction::make(),
                EditAction::make()
                    ->label('Editar')
                    ->icon('heroicon-o-pencil-square')
                    ->modalHeading(fn (DrillHoleSample $record) => "Editar Muestra #{$record->sample_number}")
                    ->modalDescription(fn (DrillHoleSample $record) => "Barreno: " . ($record->barreno?->nombre_barreno ?? 'N/A') . " | Proyecto: " . ($record->proyecto?->nombre ?? 'N/A'))
                    ->modalSubmitActionLabel('Guardar Cambios')
                    ->modalCancelActionLabel('Cerrar')
                    ->modalCancelAction(fn (TableAction $action) => $action->extraAttributes([
                        'x-on:mousedown' => '$event.preventDefault()',
                    ]))
                    ->modalWidth('3xl')
                    ->slideOver()
                    ->modalAutofocus(false)
                    ->extraModalWindowAttributes([
                        'x-on:mousedown' => "if (\$event.target.closest('.fi-modal-close-btn')) \$event.preventDefault()",
                    ])
                    ->disabled(fn (DrillHoleSample $record): bool => $record->isSent())
                    ->tooltip(fn (DrillHoleSample $record): ?string => $record->isSent()
                        ? 'Esta muestra está bloqueada: pertenece a una WO ya enviada al laboratorio.'
                        : null
                    )
                    ->form([
                        Placeholder::make('navigation_header')
                            ->hiddenLabel()
                            ->content(fn (?DrillHoleSample $record) => $record ? static::renderNavigationHeaderHtml($record) : null),

                        Placeholder::make('validation_live_status')
                            ->hiddenLabel()
                            ->content(function (Get $get, ?DrillHoleSample $record) {
                                if (!$record) return null;
                                $eval = static::evaluateSampleInterval(
                                    $record,
                                    $get('from_depth'),
                                    $get('to_depth'),
                                    $get('sample_length'),
                                    $get('weight'),
                                    $get('comentarios'),
                                    static::canSaveWithIntervalOverlap(),
                                    (bool) $get('cascade_subsequent_samples')
                                );
                                return static::renderValidationLiveStatusHtml($eval);
                            }),

                        Section::make('Intervalo de Perforación')
                            ->description('Definición de tramos y recuperación real')
                            ->icon('heroicon-o-arrows-up-down')
                            ->schema([
                                Grid::make(3)->schema([
                                    TextInput::make('from_depth')
                                        ->label('Desde (FROM)')
                                        ->numeric()
                                        ->step(0.01)
                                        ->required(fn (?DrillHoleSample $record) => !static::isControlRecord($record))
                                        ->disabled(fn (?DrillHoleSample $record) => static::isControlRecord($record))
                                        ->live(debounce: 500)
                                        ->afterStateUpdated(function (Get $get, Set $set, ?string $state) {
                                            $from = is_numeric($state) ? (float) $state : null;
                                            $to = is_numeric($get('to_depth')) ? (float) $get('to_depth') : null;
                                            if ($from !== null && $to !== null && $to > $from) {
                                                $set('length', round($to - $from, 2));
                                            }
                                            static::maybeAutofillLowRecoveryComment($get, $set);
                                        })
                                        ->rules([
                                            fn (Get $get, ?DrillHoleSample $record) => function (string $attribute, $value, \Closure $fail) use ($get, $record) {
                                                if (!$record || static::isControlRecord($record) || !is_numeric($value)) return;
                                                $from = (float) $value;
                                                $to = is_numeric($get('to_depth')) ? (float) $get('to_depth') : null;
                                                if ($from < 0) {
                                                    $fail("La profundidad 'Desde' ({$from} m) no puede ser negativa.");
                                                    return;
                                                }
                                                if ($to !== null && $from >= $to) {
                                                    $fail("La profundidad 'Desde' ({$from} m) debe ser menor que 'Hasta' ({$to} m).");
                                                    return;
                                                }
                                                if ($to !== null && !static::canSaveWithIntervalOverlap()) {
                                                    $overlap = static::findOverlappingSamples(
                                                        $record,
                                                        $from,
                                                        $to,
                                                        (bool) $get('cascade_subsequent_samples')
                                                    )->first();
                                                    if ($overlap) {
                                                        $fail("Traslape detectado con muestra #{$overlap->sample_number} ({$overlap->from_depth}m - {$overlap->to_depth}m).");
                                                    }
                                                }
                                            },
                                        ]),

                                    TextInput::make('to_depth')
                                        ->label('Hasta (TO)')
                                        ->numeric()
                                        ->step(0.01)
                                        ->required(fn (?DrillHoleSample $record) => !static::isControlRecord($record))
                                        ->disabled(fn (?DrillHoleSample $record) => static::isControlRecord($record))
                                        ->live(debounce: 500)
                                        ->afterStateUpdated(function (Get $get, Set $set, ?string $state) {
                                            $to = is_numeric($state) ? (float) $state : null;
                                            $from = is_numeric($get('from_depth')) ? (float) $get('from_depth') : null;
                                            if ($from !== null && $to !== null && $to > $from) {
                                                $set('length', round($to - $from, 2));
                                            }
                                            static::maybeAutofillLowRecoveryComment($get, $set);
                                        })
                                        ->rules([
                                            fn (Get $get, ?DrillHoleSample $record) => function (string $attribute, $value, \Closure $fail) use ($get, $record) {
                                                if (!$record || static::isControlRecord($record) || !is_numeric($value)) return;
                                                $to = (float) $value;
                                                $from = is_numeric($get('from_depth')) ? (float) $get('from_depth') : null;
                                                if ($from !== null && $from >= $to) {
                                                    $fail("La profundidad 'Hasta' ({$to} m) debe ser mayor que 'Desde' ({$from} m).");
                                                    return;
                                                }
                                                $barreno = $record->barreno ?: DrillHole::find($record->barreno_id);
                                                if ($barreno?->max_depth !== null && (float)$barreno->max_depth > 0 && $to > (float)$barreno->max_depth + 0.001) {
                                                    $fail("La profundidad 'Hasta' ({$to} m) excede la profundidad máxima del barreno ({$barreno->max_depth} m).");
                                                    return;
                                                }
                                                if ($from !== null && !static::canSaveWithIntervalOverlap()) {
                                                    $overlap = static::findOverlappingSamples(
                                                        $record,
                                                        $from,
                                                        $to,
                                                        (bool) $get('cascade_subsequent_samples')
                                                    )->first();
                                                    if ($overlap) {
                                                        $fail("Traslape detectado con muestra #{$overlap->sample_number} ({$overlap->from_depth}m - {$overlap->to_depth}m).");
                                                    }
                                                }
                                            },
                                        ]),

                                    TextInput::make('length')
                                        ->label('Longitud (m)')
                                        ->disabled()
                                        ->dehydrated()
                                        ->numeric()
                                        ->step(0.01)
                                        ->formatStateUsing(function ($state, ?DrillHoleSample $record, Get $get) {
                                            if ($state !== null && $state !== '') return $state;
                                            $from = (float) $get('from_depth');
                                            $to = (float) $get('to_depth');
                                            return ($to > $from) ? round($to - $from, 2) : ($record?->length ?? null);
                                        })
                                        ->helperText('Diferencia automática TO - FROM'),
                                ]),

                                Grid::make(2)->schema([
                                    TextInput::make('sample_length')
                                        ->label('Recuperación (Sample Length) [m]')
                                        ->numeric()
                                        ->step(0.01)
                                        ->disabled(fn (?DrillHoleSample $record) => static::isControlRecord($record))
                                        ->live(debounce: 500)
                                        ->afterStateUpdated(function (Get $get, Set $set) {
                                            static::maybeAutofillLowRecoveryComment($get, $set);
                                        })
                                        ->helperText('Testigo físico recuperado en metros')
                                        ->rules([
                                            fn (Get $get, ?DrillHoleSample $record) => function (string $attribute, $value, \Closure $fail) use ($get, $record) {
                                                if (!$record || static::isControlRecord($record) || $value === null || $value === '') return;
                                                $recup = (float) $value;
                                                $from = is_numeric($get('from_depth')) ? (float) $get('from_depth') : null;
                                                $to = is_numeric($get('to_depth')) ? (float) $get('to_depth') : null;
                                                if ($from !== null && $to !== null && $to > $from) {
                                                    $len = round($to - $from, 2);
                                                    if ($recup > $len + 0.001) {
                                                        $fail("La recuperación ({$recup} m) no puede ser mayor que la longitud ({$len} m).");
                                                    }
                                                }
                                            },
                                        ]),

                                    Select::make('core_size')
                                        ->label('Diámetro (Core Size)')
                                        ->options(DrillHoleSample::CORE_SIZE_OPTIONS)
                                        ->visible(fn(Get $get, ?DrillHoleSample $record) => !static::isControlRecord($record) || str_contains(strtoupper(trim((string) $get('control_type'))), 'DUP'))
                                        ->placeholder('Seleccione diámetro...'),
                                ]),

                                Checkbox::make('cascade_subsequent_samples')
                                    ->label('Recalcular muestras posteriores en cascada')
                                    ->default(false)
                                    ->afterStateHydrated(fn (Checkbox $component) => $component->state(false))
                                    ->live()
                                    ->visible(fn (?DrillHoleSample $record) => !static::isControlRecord($record))
                                    ->helperText(function (Get $get, ?DrillHoleSample $record): string {
                                        if (!$record || $record->to_depth === null) {
                                            return 'Actívalo si cambiaste "Hasta (TO)" y quieres recorrer automáticamente las profundidades de las muestras siguientes (no afecta las ya enviadas al laboratorio).';
                                        }

                                        $newTo = is_numeric($get('to_depth')) ? (float) $get('to_depth') : null;
                                        $origTo = (float) $record->to_depth;

                                        if ($newTo === null || abs($newTo - $origTo) < 0.0001) {
                                            return 'Actívalo si cambiaste "Hasta (TO)" y quieres recorrer automáticamente las profundidades de las muestras siguientes (no afecta las ya enviadas al laboratorio).';
                                        }

                                        $diff = round($newTo - $origTo, 2);
                                        $sign = $diff > 0 ? '+' : '';

                                        $subsequent = DrillHoleSample::where('barreno_id', $record->barreno_id)
                                            ->where('from_depth', '>=', $origTo)
                                            ->where('id', '!=', $record->id)
                                            ->with('workOrder')
                                            ->get();

                                        if ($subsequent->isEmpty()) {
                                            return "No hay muestras posteriores a {$origTo}m para desplazar.";
                                        }

                                        $movableCount = $subsequent->filter(fn (DrillHoleSample $s) => !$s->isSent())->count();
                                        $sentCount = $subsequent->count() - $movableCount;

                                        $msg = "Si se activa, se desplazarán {$movableCount} muestra(s) posterior(es) en {$sign}{$diff} m.";
                                        if ($sentCount > 0) {
                                            $msg .= " ({$sentCount} muestra(s) ya enviada(s) al laboratorio no se moverán).";
                                        }

                                        return $msg;
                                    }),
                            ]),

                        Section::make('Propiedades Físicas y QA/QC')
                            ->description('Parámetros de masa y controles')
                            ->icon('heroicon-o-scale')
                            ->schema([
                                Grid::make(2)->schema([
                                    TextInput::make('weight')
                                        ->label('Peso (kg)')
                                        ->numeric()
                                        ->step(0.001)
                                        ->rules(['decimal:0,3'])
                                        ->live(debounce: 500)
                                        ->columnSpan(fn (?DrillHoleSample $record) => static::isControlRecord($record) ? 1 : 2)
                                        ->helperText(function (Get $get, ?DrillHoleSample $record) {
                                            $settings = SampleSetting::getSettings();
                                            $min = $settings->min_sample_weight ?? 0.50;
                                            $max = $settings->max_sample_weight ?? 15.00;
                                            if (static::isControlRecord($record)) {
                                                $ctrlType = $get('control_type') ?: $record?->control_type;
                                                if (static::isStandardControlType($ctrlType)) {
                                                    $stdWeight = $settings->standard_weight ?? 0.065;
                                                    return "Peso de referencia CRM: ~{$stdWeight} kg (máx. {$max} kg)";
                                                }
                                                return "Peso mayor a 0 kg (máx. {$max} kg)";
                                            }
                                            return "Rango esperado: {$min} kg a {$max} kg";
                                        }),

                                    Select::make('control_type')
                                        ->label('Tipo de Control')
                                        ->options(function (?DrillHoleSample $record, Page $livewire) {
                                            $blank = method_exists($livewire, 'getBlankLabelProperty') ? $livewire->blankLabel : 'BLANK-ML';
                                            $options = [
                                                'Standard'  => 'Standard',
                                                $blank      => $blank,
                                                'Duplicate' => 'Duplicate',
                                            ];
                                            if ($record && !empty($record->control_type) && !isset($options[$record->control_type])) {
                                                $options[$record->control_type] = $record->control_type;
                                            }
                                            return $options;
                                        })
                                        ->formatStateUsing(function ($state, ?DrillHoleSample $record) {
                                            if (!$state) {
                                                return $record?->standard_sample_id ? 'Standard' : null;
                                            }
                                            if (static::isStandardControlType((string) $state)) return 'Standard';
                                            $val = strtoupper(trim((string) $state));
                                            if (str_contains($val, 'DUP')) return 'Duplicate';
                                            return $state;
                                        })
                                        ->live()
                                        ->afterStateUpdated(function (Set $set, ?string $state) {
                                            if (!static::isStandardControlType($state)) {
                                                $set('standard_sample_id', null);
                                            }
                                            $val = strtoupper(trim((string) $state));
                                            if (!str_contains($val, 'DUP')) {
                                                $set('duplicate_sample_id', null);
                                                $set('core_size', null);
                                            }
                                        })
                                        ->visible(fn (?DrillHoleSample $record) => static::isControlRecord($record))
                                        ->required(fn (?DrillHoleSample $record) => static::isControlRecord($record)),

                                    Select::make('standard_sample_id')
                                        ->label('Tipo de Estándar (STD)')
                                        ->options(function (?DrillHoleSample $record) {
                                            return StandardSample::query()
                                                ->where(function ($query) use ($record) {
                                                    $query->where('status', true);
                                                    if ($record?->standard_sample_id) {
                                                        $query->orWhere('id', $record->standard_sample_id);
                                                    }
                                                })
                                                ->orderBy('standard_name')
                                                ->pluck('standard_name', 'id')
                                                ->toArray();
                                        })
                                        ->searchable()
                                        ->preload()
                                        ->placeholder('Seleccione un estándar...')
                                        ->columnSpanFull()
                                        ->required(function (Get $get, ?DrillHoleSample $record) {
                                            if (!static::isControlRecord($record)) return false;
                                            return static::isStandardControlType($get('control_type'));
                                        })
                                        ->visible(function (Get $get, ?DrillHoleSample $record) {
                                            if (!static::isControlRecord($record)) return false;
                                            return static::isStandardControlType($get('control_type'));
                                        }),

                                    Select::make('duplicate_sample_id')
                                        ->label('Muestra Original a Duplicar')
                                        ->options(function (?DrillHoleSample $record, Page $livewire) {
                                            $barrenoId = $record?->barreno_id ?? $livewire->selectedBarrenoId;
                                            if (!$barrenoId) {
                                                return [];
                                            }
                                            return DrillHoleSample::query()
                                                ->where('barreno_id', $barrenoId)
                                                ->where(function ($query) use ($record) {
                                                    $query->where('sample_type', 'O');
                                                    if ($record?->duplicate_sample_id) {
                                                        $query->orWhere('id', $record->duplicate_sample_id);
                                                    }
                                                })
                                                ->when($record, fn($q) => $q->where('id', '!=', $record->id))
                                                ->select(['id', 'sample_number', 'from_depth', 'to_depth'])
                                                ->orderBy('sample_number', 'asc')
                                                ->get()
                                                ->mapWithKeys(function ($s) {
                                                    $depth = ($s->from_depth !== null && $s->to_depth !== null)
                                                        ? " ({$s->from_depth}m - {$s->to_depth}m)"
                                                        : '';
                                                    return [$s->id => "{$s->sample_number}{$depth}"];
                                                })
                                                ->toArray();
                                        })
                                        ->searchable()
                                        ->preload()
                                        ->placeholder('Seleccione la muestra original...')
                                        ->columnSpanFull()
                                        ->required(function (Get $get, ?DrillHoleSample $record) {
                                            if (!static::isControlRecord($record)) return false;
                                            $ctrl = strtoupper(trim((string) $get('control_type')));
                                            return str_contains($ctrl, 'DUP');
                                        })
                                        ->visible(function (Get $get, ?DrillHoleSample $record) {
                                            if (!static::isControlRecord($record)) return false;
                                            $ctrl = strtoupper(trim((string) $get('control_type')));
                                            return str_contains($ctrl, 'DUP');
                                        }),
                                ]),
                            ]),

                        Section::make('Observaciones')
                            ->description('Notas geológicas u operativas')
                            ->icon('heroicon-o-document-text')
                            ->schema([
                                Textarea::make('comentarios')
                                    ->label('Comentarios')
                                    ->placeholder('Observaciones relevantes sobre la muestra o el tramo...')
                                    ->rows(3)
                                    ->required(function (Get $get, ?DrillHoleSample $record) {
                                        if (!$record || static::isControlRecord($record)) return false;
                                        $from = is_numeric($get('from_depth')) ? (float) $get('from_depth') : null;
                                        $to = is_numeric($get('to_depth')) ? (float) $get('to_depth') : null;
                                        $sl = is_numeric($get('sample_length')) ? (float) $get('sample_length') : null;
                                        if ($from === null || $to === null || $to <= $from || $sl === null) return false;
                                        return DrillHoleSample::isLowRecovery(round($to - $from, 2), $sl);
                                    })
                                    ->validationMessages([
                                        'required' => 'Baja recuperación detectada (Recuperación < Longitud): los Comentarios no pueden estar vacíos.',
                                    ])
                                    ->columnSpanFull(),
                            ]),
                    ])
                    ->extraModalFooterActions(function (DrillHoleSample $record, Page $livewire): array {
                        $allIds = static::getOrderedBarrenoSampleIds($record->barreno_id);
                        $currentIndex = array_search($record->id, $allIds);
                        $total = count($allIds);
                        $prevId = ($currentIndex !== false && $currentIndex > 0) ? $allIds[$currentIndex - 1] : null;
                        $nextId = ($currentIndex !== false && $currentIndex < $total - 1) ? $allIds[$currentIndex + 1] : null;

                        $actions = [];
                        if ($prevId) {
                            $actions[] = TableAction::make('prev_sample_footer')
                                ->label('← Anterior')
                                ->color('gray')
                                ->action(fn () => $livewire->navigateEditSample($prevId));
                        }
                        if ($nextId) {
                            $actions[] = TableAction::make('next_sample_footer')
                                ->label('Siguiente →')
                                ->color('gray')
                                ->action(fn () => $livewire->navigateEditSample($nextId));
                        }
                        return $actions;
                    })
                    ->mutateDataUsing(function (?DrillHoleSample $record, array $data): array {
                        if (!static::isControlRecord($record)
                            && isset($data['from_depth'], $data['to_depth'])
                            && is_numeric($data['from_depth'])
                            && is_numeric($data['to_depth'])
                        ) {
                            $data['length'] = round((float) $data['to_depth'] - (float) $data['from_depth'], 2);
                        }

                        return $data;
                    })
                    ->before(function (EditAction $action, DrillHoleSample $record, array $data) {
                        $statePrefix = "mountedActions.{$action->getNestingIndex()}.data.";
                        $failValidation = function (string $field, string $message) use ($statePrefix): never {
                            Notification::make()
                                ->title('No se puede guardar la muestra')
                                ->body($message)
                                ->danger()
                                ->send();

                            throw \Illuminate\Validation\ValidationException::withMessages([
                                $statePrefix . $field => $message,
                            ]);
                        };

                        if (static::isControlRecord($record)) {
                            $ctrl = strtoupper(trim((string)($data['control_type'] ?? '')));
                            if (empty($ctrl)) {
                                $failValidation('control_type', 'El Tipo de Control es requerido.');
                            }
                            if (static::isStandardControlType($ctrl) && empty($data['standard_sample_id'])) {
                                $failValidation('standard_sample_id', 'El Estándar de Referencia es requerido.');
                            }
                            if (str_contains($ctrl, 'DUP') && empty($data['duplicate_sample_id'])) {
                                $failValidation('duplicate_sample_id', 'La Muestra Original a duplicar es requerida.');
                            }
                            if (isset($data['weight']) && trim((string)$data['weight']) !== '') {
                                $wVal = (float)$data['weight'];
                                $maxWeight = (float) (\App\Models\SampleSetting::getSettings()->max_sample_weight ?? 15.00);
                                if ($wVal <= 0 || $wVal > $maxWeight) {
                                    $failValidation('weight', "El Peso ({$wVal} kg) debe ser mayor a 0 kg y no superar {$maxWeight} kg.");
                                }
                            }
                        } else {
                            $from = isset($data['from_depth']) && is_numeric($data['from_depth']) ? (float)$data['from_depth'] : null;
                            $to = isset($data['to_depth']) && is_numeric($data['to_depth']) ? (float)$data['to_depth'] : null;
                            $recup = isset($data['sample_length']) && is_numeric($data['sample_length']) ? (float)$data['sample_length'] : null;
                            $weight = isset($data['weight']) && is_numeric($data['weight']) ? (float)$data['weight'] : null;

                            $eval = static::evaluateSampleInterval(
                                $record,
                                $from,
                                $to,
                                $recup,
                                $weight,
                                $data['comentarios'] ?? $record->comentarios,
                                static::canSaveWithIntervalOverlap(),
                                (bool) ($data['cascade_subsequent_samples'] ?? false)
                            );

                            if (!empty($eval['errors'])) {
                                $msg = implode(' ', $eval['errors']);
                                Notification::make()
                                    ->title('No se puede guardar la muestra')
                                    ->body($msg)
                                    ->danger()
                                    ->send();

                                throw \Illuminate\Validation\ValidationException::withMessages([
                                    $statePrefix . 'from_depth' => $eval['errors'][0],
                                ]);
                            }
                        }
                    })
                    ->using(function (DrillHoleSample $record, array $data): DrillHoleSample {
                        $shouldCascade = (bool) ($data['cascade_subsequent_samples'] ?? false);
                        unset($data['cascade_subsequent_samples']);

                        if (!static::isControlRecord($record) && isset($data['from_depth'], $data['to_depth']) && is_numeric($data['from_depth']) && is_numeric($data['to_depth'])) {
                            $data['length'] = round((float)$data['to_depth'] - (float)$data['from_depth'], 2);
                        }
                        if (static::isControlRecord($record)) {
                            $data['from_depth'] = null;
                            $data['to_depth'] = null;
                            $data['length'] = null;
                            $data['sample_length'] = null;

                            if (static::isStandardControlType($data['control_type'] ?? null)) {
                                $data['control_type'] = 'Standard';
                            } else {
                                $data['standard_sample_id'] = null;
                            }

                            $ctrl = strtoupper(trim((string)($data['control_type'] ?? '')));
                            if (!str_contains($ctrl, 'DUP')) {
                                $data['duplicate_sample_id'] = null;
                                $data['core_size'] = null;
                            }
                        }

                        if ($shouldCascade && !static::isControlRecord($record)) {
                            $record->update($data);
                        } else {
                            DrillHoleSampleObserver::withoutDepthCascade(fn () => $record->update($data));
                        }

                        return $record;
                    })
                    ->after(function (DrillHoleSample $record, Page $livewire) {
                        unset(static::$orderedSampleIdsCache[$record->barreno_id]);
                        $this->cachedBarrenoMetrics = null;
                        $this->cachedIntervalIssues = null;
                        app(SampleValidationService::class)->validateDraftsForBarreno($record->barreno_id);
                        if (method_exists($livewire, 'flushCachedTableRecords')) {
                            $livewire->flushCachedTableRecords();
                        }
                        Notification::make()
                            ->title("Muestra {$record->sample_number} actualizada")
                            ->body("Datos guardados y validaciones de perforación sincronizadas con éxito.")
                            ->success()
                            ->send();
                    }),
                DeleteAction::make()
                    ->label('Eliminar')
                    ->visible(fn (): bool => !$isCoreshack)
                    ->authorize(fn (DrillHoleSample $record): bool => !$isCoreshack)
                    ->disabled(fn (DrillHoleSample $record): bool => $record->isSent())
                    ->tooltip(fn (DrillHoleSample $record): ?string => $record->isSent()
                        ? 'No se puede eliminar: esta muestra pertenece a una WO ya enviada al laboratorio.'
                        : null
                    )
                    ->requiresConfirmation()
                    ->modalHeading('Eliminar Muestra')
                    ->modalDescription('¿Estás seguro de que deseas eliminar esta muestra? Esta acción no se puede deshacer.')
                    ->modalSubmitActionLabel('Sí, eliminar')
                    ->after(function (): void {
                        $this->cachedBarrenoMetrics = null;
                        $this->cachedIntervalIssues = null;
                    }),
            ])
            ->filters([
                SelectFilter::make('tipo_muestra')
                    ->label('Tipo de Muestra')
                    ->placeholder('Todos los tipos')
                    ->options([
                        'O'         => 'Originales (O)',
                        'standard'  => 'Estándares (STD)',
                        'blank'     => 'Blancos (BLANK)',
                        'duplicate' => 'Duplicados (DUP)',
                        'control'   => 'Todos los Controles (QA/QC)',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if (!$value) {
                            return $query;
                        }

                        return match ($value) {
                            'O' => $query->where(function (Builder $q) {
                                $q->where('sample_type', 'O')
                                  ->orWhere('sample_type', 'Original')
                                  ->orWhere(fn($sub) => $sub->whereNull('sample_type')->whereNull('control_type'));
                            }),
                            'standard' => $query->where(function (Builder $q) {
                                $q->where(function ($sub) {
                                    $sub->where('control_type', 'Standard')
                                        ->orWhere('control_type', 'Estándar')
                                        ->orWhere('control_type', 'like', 'STD-%');
                                });
                            }),
                            'blank' => $query->where(function (Builder $q) {
                                $q->where(function ($sub) {
                                    $sub->where('control_type', 'like', 'Blank%')
                                        ->orWhere('control_type', 'like', 'BLANK%')
                                        ->orWhere('control_type', 'Blanco');
                                });
                            }),
                            'duplicate' => $query->where(function (Builder $q) {
                                $q->whereNotNull('duplicate_sample_id')
                                  ->orWhere('control_type', 'like', '%Dup%')
                                  ->orWhere('control_type', 'like', '%DUP%')
                                  ->orWhere('control_type', 'Duplicado');
                            }),
                            'control' => $query->where('sample_type', 'Control'),
                            default => $query,
                        };
                    }),

                SelectFilter::make('work_order_status')
                    ->label('Estado Work Order')
                    ->placeholder('Todas las muestras')
                    ->options([
                        'with_wo'    => 'Con Work Order asignada',
                        'without_wo' => 'Sin Work Order (Pendientes)',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'with_wo'    => $query->whereNotNull('work_order_id'),
                            'without_wo' => $query->whereNull('work_order_id'),
                            default      => $query,
                        };
                    }),

                SelectFilter::make('work_order_id')
                    ->label('Work Order')
                    ->placeholder('Cualquier Work Order')
                    ->relationship('workOrder', 'work_order_code')
                    ->searchable()
                    ->preload(),

                SelectFilter::make('core_size')
                    ->label('Core Size')
                    ->placeholder('Todos los tamaños')
                    ->options(DrillHoleSample::CORE_SIZE_OPTIONS + [
                        'sin_asignar' => 'Sin Core Size (Pendientes)',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if (!$value) {
                            return $query;
                        }

                        if ($value === 'sin_asignar') {
                            return $query->eligibleForCoreSize()->where(function (Builder $q) {
                                $q->whereNull('core_size')->orWhere('core_size', '');
                            });
                        }

                        return $query->where('core_size', $value);
                    }),

                SelectFilter::make('weight_status')
                    ->label('Estado de Peso')
                    ->placeholder('Todos los pesos')
                    ->options([
                        'without_weight'     => 'Sin peso (Pendientes)',
                        'without_weight_std' => 'Estándares (STD) sin peso',
                        'with_weight'        => 'Con peso capturado',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'without_weight' => $query->whereNull('weight'),
                            'without_weight_std' => $query->whereNull('weight')->where(function (Builder $q) {
                                $q->whereNotNull('standard_sample_id')
                                    ->orWhere('control_type', 'Standard')
                                    ->orWhere('control_type', 'Estándar')
                                    ->orWhere('control_type', 'like', 'STD-%');
                            }),
                            'with_weight' => $query->whereNotNull('weight'),
                            default => $query,
                        };
                    }),

                SelectFilter::make('interval_status')
                    ->label('Continuidad (GAPs / Traslapes)')
                    ->placeholder('Todas las muestras')
                    ->options([
                        'any_issue' => 'Con traslapes o GAPs sin validar',
                        'overlaps'  => 'Solo con traslapes',
                        'gaps'      => 'Solo con GAPs sin validar',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        $value = $data['value'] ?? null;
                        if (!$value) {
                            return $query;
                        }

                        $issues = $this->getBarrenoIntervalIssues();
                        $ids = match ($value) {
                            'overlaps'  => $issues['overlap_sample_ids'],
                            'gaps'      => $issues['gap_sample_ids'],
                            'any_issue' => $issues['all_issue_ids'],
                            default     => [],
                        };

                        if (empty($ids)) {
                            return $query->whereRaw('1 = 0');
                        }

                        return $query->whereIn('id', $ids);
                    }),
            ])
            ->headerActions([
                TableAction::make('intervalContinuityIndicator')
                    ->label(function (): string {
                        $issues = $this->getBarrenoIntervalIssues();
                        $overlaps = $issues['overlaps_count'];
                        $gaps = $issues['gaps_count'];

                        if ($overlaps === 0 && $gaps === 0) {
                            return 'Continuidad OK';
                        }

                        if ($overlaps > 0 && $gaps > 0) {
                            return "Traslapes: {$overlaps} · GAPs: {$gaps}";
                        }

                        if ($overlaps > 0) {
                            return "Traslapes: {$overlaps}";
                        }

                        return "GAPs sin validar: {$gaps}";
                    })
                    ->icon(function (): string {
                        $issues = $this->getBarrenoIntervalIssues();
                        return ($issues['overlaps_count'] > 0 || $issues['gaps_count'] > 0)
                            ? 'heroicon-o-exclamation-triangle'
                            : 'heroicon-o-check-circle';
                    })
                    ->color(function (): string {
                        $issues = $this->getBarrenoIntervalIssues();
                        if ($issues['overlaps_count'] > 0) {
                            return 'danger';
                        }
                        if ($issues['gaps_count'] > 0) {
                            return 'warning';
                        }
                        return 'success';
                    })
                    ->tooltip(function (): string {
                        $issues = $this->getBarrenoIntervalIssues();
                        if ($issues['overlaps_count'] === 0 && $issues['gaps_count'] === 0) {
                            return 'No hay traslapes ni GAPs sin validar en este barreno';
                        }

                        return 'Haz clic para filtrar o mostrar las muestras involucradas en traslapes o GAPs sin validar';
                    })
                    ->visible(fn (): bool => (bool) $this->selectedBarrenoId && !$isCoreshack)
                    ->action(function (): void {
                        $current = $this->tableFilters['interval_status']['value'] ?? null;
                        $this->tableFilters['interval_status']['value'] = $current === 'any_issue' ? null : 'any_issue';
                        $this->resetPage();
                    }),
                TableAction::make('missingWeightIndicator')
                    ->label(function (): string {
                        $missing = $this->missingWeightCount;
                        $missingStd = $this->missingStdWeightCount;

                        if ($missing === 0) {
                            return 'Pesos completos';
                        }

                        if ($missingStd > 0) {
                            return "Sin peso: {$missing} ({$missingStd} STD)";
                        }

                        return "Sin peso: {$missing}";
                    })
                    ->icon(fn (): string => $this->missingWeightCount > 0 ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-check-circle')
                    ->color(fn (): string => $this->missingStdWeightCount > 0 ? 'danger' : ($this->missingWeightCount > 0 ? 'warning' : 'success'))
                    ->tooltip(fn (): string => $this->missingWeightCount > 0
                        ? 'Haz clic para filtrar o mostrar todas las muestras pendientes de peso'
                        : 'Todas las muestras de este barreno tienen peso registrado')
                    ->visible(fn (): bool => (bool) $this->selectedBarrenoId)
                    ->action(function (): void {
                        $current = $this->tableFilters['weight_status']['value'] ?? null;
                        $this->tableFilters['weight_status']['value'] = $current === 'without_weight' ? null : 'without_weight';
                        $this->resetPage();
                    }),
                TableAction::make('qcPhotosEvidence')
                    ->label(function () {
                        $pending = $this->pendingQcPhotosCount;
                        return $pending > 0 ? "Fotos QC ({$pending} pendientes)" : 'Fotos QC';
                    })
                    ->icon('heroicon-o-camera')
                    ->color(fn () => $this->pendingQcPhotosCount > 0 ? 'warning' : 'gray')
                    ->url(fn () => \App\Filament\Pages\QcPhotoEvidence::getUrl(['barrenoId' => $this->selectedBarrenoId, 'filter' => 'pending']))
                    ->visible(fn () => (bool) $this->selectedBarrenoId),
                TableAction::make('assignCoreSizeHeader')
                    ->label('Asignar Core Size')
                    ->icon('heroicon-o-circle-stack')
                    ->color('info')
                    ->form(function () {
                        return [
                            Select::make('scope')
                                ->label('Aplicar a')
                                ->options([
                                    'all'    => 'Todas las muestras guardadas del barreno',
                                    'range'  => 'Rango de muestras (Muestra Inicio X a Muestra Fin Y)',
                                    'single' => 'Muestra única',
                                ])
                                ->default('all')
                                ->live(),

                            TextInput::make('sample_start')
                                ->label('Muestra Inicio (X)')
                                ->placeholder('Ej: ML157100')
                                ->required(fn(Get $get) => in_array($get('scope'), ['range', 'single']))
                                ->hidden(fn(Get $get) => $get('scope') === 'all'),

                            TextInput::make('sample_end')
                                ->label('Muestra Fin (Y)')
                                ->placeholder('Ej: ML157110')
                                ->required(fn(Get $get) => $get('scope') === 'range')
                                ->hidden(fn(Get $get) => $get('scope') !== 'range'),

                            Select::make('core_size')
                                ->label('Tamaño de Núcleo (Core Size)')
                                ->options(DrillHoleSample::CORE_SIZE_OPTIONS)
                                ->required()
                                ->native(false),
                        ];
                    })
                    ->modalHeading('Asignar Core Size a Muestras del Barreno')
                    ->action(function (array $data) {
                        $barrenoId = $this->selectedBarrenoId;
                        if (!$barrenoId) return;

                        $query = DrillHoleSample::where('barreno_id', $barrenoId)
                            ->where('is_archived', false)
                            ->whereDoesntHave('workOrder', fn($q) => $q->where('sent_to_lab', true)->orWhereHas('drillHoleSamples', fn($s) => $s->where('is_archived', true)));
                        $scope = $data['scope'] ?? 'all';
                        $coreSize = $data['core_size'];
                        $targetIds = [];

                        if ($scope === 'all') {
                            $targetIds = (clone $query)->pluck('id')->all();
                        } elseif ($scope === 'single') {
                            $start = trim((string) ($data['sample_start'] ?? ''));
                            $targetIds = (clone $query)
                                ->where('sample_number', $start)
                                ->pluck('id')
                                ->all();
                        } elseif ($scope === 'range') {
                            $start = trim((string) ($data['sample_start'] ?? ''));
                            $end   = trim((string) ($data['sample_end'] ?? ''));

                            $allSamples = (clone $query)->get(['id', 'sample_number']);
                            $targetIds = $this->getSampleIdsInRange($allSamples, $start, $end);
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

                        $this->flushCachedTableRecords();

                        Notification::make()
                            ->title('Core Size asignado')
                            ->body("Core Size {$coreSize} asignado a {$updatedCount} muestra(s).")
                            ->success()
                            ->send();
                    }),
                TableAction::make('assignWorkOrderHeader')
                    ->label('Asignar Work Order')
                    ->icon('heroicon-o-briefcase')
                    ->color('info')
                    ->visible(fn () => (bool) $this->selectedBarrenoId)
                    ->fillForm(function (): array {
                        $barrenoId = $this->selectedBarrenoId;
                        $firstPending = $barrenoId
                            ? DrillHoleSample::where('barreno_id', $barrenoId)
                                ->where('is_archived', false)
                                ->whereNull('work_order_id')
                                ->orderBy('sample_number', 'asc')
                                ->value('sample_number')
                            : null;

                        return [
                            'scope'        => 'next_batch',
                            'batch_size'   => 75,
                            'sample_start' => $firstPending ?? '',
                            'sample_end'   => '',
                        ];
                    })
                    ->form(function (): array {
                        $barrenoId = $this->selectedBarrenoId;

                        return [
                            Select::make('scope')
                                ->label('Aplicar a')
                                ->options([
                                    'next_batch'  => 'Siguiente bloque de N muestras pendientes (sin WO)',
                                    'range'       => 'Rango de muestras (Muestra Inicio X a Muestra Fin Y)',
                                    'all_pending' => 'Todas las muestras pendientes (sin WO) del barreno',
                                    'all'         => 'Todas las muestras guardadas del barreno (incluyendo reasignación)',
                                    'single'      => 'Muestra única',
                                ])
                                ->default('next_batch')
                                ->live(),

                            TextInput::make('batch_size')
                                ->label('Cantidad de muestras del bloque (N)')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(2000)
                                ->default(75)
                                ->required(fn(Get $get) => $get('scope') === 'next_batch')
                                ->hidden(fn(Get $get) => $get('scope') !== 'next_batch')
                                ->live(debounce: 300),

                            Placeholder::make('batch_preview')
                                ->label('Vista previa de asignación')
                                ->hidden(fn(Get $get) => !in_array($get('scope'), ['next_batch', 'all_pending']))
                                ->content(function (Get $get) use ($barrenoId): HtmlString {
                                    if (!$barrenoId) {
                                        return new HtmlString('');
                                    }

                                    $pendingSamples = DrillHoleSample::where('barreno_id', $barrenoId)
                                        ->where('is_archived', false)
                                        ->whereNull('work_order_id')
                                        ->orderBy('sample_number', 'asc')
                                        ->get(['id', 'sample_number']);

                                    $totalPending = $pendingSamples->count();
                                    if ($totalPending === 0) {
                                        return new HtmlString('<span class="text-xs font-semibold text-emerald-600 dark:text-emerald-400">✓ Todas las muestras de este barreno ya tienen Work Order asignada.</span>');
                                    }

                                    if ($get('scope') === 'all_pending') {
                                        $first = e($pendingSamples->first()->sample_number);
                                        $last  = e($pendingSamples->last()->sample_number);
                                        return new HtmlString("<span class=\"text-xs text-gray-600 dark:text-gray-300\">Se asignarán las <strong>{$totalPending}</strong> muestras pendientes: desde <strong>{$first}</strong> hasta <strong>{$last}</strong>.</span>");
                                    }

                                    $n = max(1, (int) ($get('batch_size') ?: 75));
                                    $slice = $pendingSamples->take($n);
                                    $count = $slice->count();
                                    $first = e($slice->first()->sample_number);
                                    $last  = e($slice->last()->sample_number);

                                    return new HtmlString("<span class=\"text-xs text-gray-600 dark:text-gray-300\">Pendientes sin WO: <strong>{$totalPending}</strong>. Este bloque tomará <strong>{$count}</strong> muestra(s): desde <strong>{$first}</strong> hasta <strong>{$last}</strong>.</span>");
                                }),

                            TextInput::make('sample_start')
                                ->label('Muestra Inicio (X)')
                                ->placeholder('Ej: ML157100')
                                ->required(fn(Get $get) => in_array($get('scope'), ['range', 'single']))
                                ->hidden(fn(Get $get) => !in_array($get('scope'), ['range', 'single'])),

                            TextInput::make('sample_end')
                                ->label('Muestra Fin (Y)')
                                ->placeholder('Ej: ML157175')
                                ->required(fn(Get $get) => $get('scope') === 'range')
                                ->hidden(fn(Get $get) => $get('scope') !== 'range'),

                            $this->getWorkOrderSelectField(),
                        ];
                    })
                    ->modalHeading('Asignar Work Order a Muestras del Barreno')
                    ->modalDescription('Selecciona el bloque o rango de muestras y la Orden de Trabajo a asignar.')
                    ->action(function (array $data) {
                        $barrenoId = $this->selectedBarrenoId;
                        if (!$barrenoId) return;

                        $baseQuery = DrillHoleSample::where('barreno_id', $barrenoId)
                            ->where('is_archived', false)
                            ->whereDoesntHave('workOrder', fn($q) => $q->where('sent_to_lab', true)->orWhereHas('drillHoleSamples', fn($s) => $s->where('is_archived', true)))
                            ->orderBy('sample_number', 'asc');

                        $scope = $data['scope'] ?? 'next_batch';
                        $targetIds = [];

                        if ($scope === 'all') {
                            $targetIds = (clone $baseQuery)->pluck('id')->all();
                        } elseif ($scope === 'all_pending') {
                            $targetIds = (clone $baseQuery)->whereNull('work_order_id')->pluck('id')->all();
                        } elseif ($scope === 'next_batch') {
                            $n = max(1, (int) ($data['batch_size'] ?? 75));
                            $targetIds = (clone $baseQuery)
                                ->whereNull('work_order_id')
                                ->limit($n)
                                ->pluck('id')
                                ->all();
                        } elseif ($scope === 'single') {
                            $start = trim((string) ($data['sample_start'] ?? ''));
                            $targetIds = (clone $baseQuery)
                                ->where('sample_number', $start)
                                ->pluck('id')
                                ->all();
                        } elseif ($scope === 'range') {
                            $start = trim((string) ($data['sample_start'] ?? ''));
                            $end   = trim((string) ($data['sample_end'] ?? ''));
                            $allSamples = (clone $baseQuery)->get(['id', 'sample_number']);
                            $targetIds = $this->getSampleIdsInRange($allSamples, $start, $end);
                        }

                        $this->executeWorkOrderAssignment($targetIds, (int) $data['work_order_id']);
                    }),
            ])
            ->bulkActions([
                BulkAction::make('exportExcel')
                    ->label('Exportar Excel')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => $this->exportSamplesToExcel($records)),
                BulkAction::make('assignCoreSize')
                    ->label('Asignar Core Size')
                    ->icon('heroicon-o-circle-stack')
                    ->color('info')
                    ->form(function (Collection $records) {
                        $sorted = $records->sortBy(function ($s) {
                            if (preg_match('/(\d+)/', (string) $s->sample_number, $m)) {
                                return (int) $m[1];
                            }
                            return $s->sample_number;
                        })->values();

                        $firstNum = $sorted->first()?->sample_number ?? '';
                        $lastNum  = $sorted->last()?->sample_number ?? '';

                        return [
                            Select::make('scope')
                                ->label('Aplicar a')
                                ->options([
                                    'range'  => 'Rango seleccionado (Muestra Inicio a Fin)',
                                    'single' => 'Muestra única',
                                    'all'    => 'Todas las muestras del barreno',
                                ])
                                ->default($sorted->count() > 1 ? 'range' : 'single')
                                ->live(),

                            TextInput::make('sample_start')
                                ->label('Muestra Inicio (X)')
                                ->default($firstNum)
                                ->required(fn(Get $get) => in_array($get('scope'), ['range', 'single']))
                                ->hidden(fn(Get $get) => $get('scope') === 'all'),

                            TextInput::make('sample_end')
                                ->label('Muestra Fin (Y)')
                                ->default($lastNum)
                                ->required(fn(Get $get) => $get('scope') === 'range')
                                ->hidden(fn(Get $get) => $get('scope') !== 'range'),

                            Select::make('core_size')
                                ->label('Tamaño de Núcleo (Core Size)')
                                ->options(DrillHoleSample::CORE_SIZE_OPTIONS)
                                ->required()
                                ->native(false),
                        ];
                    })
                    ->modalHeading('Asignar Core Size masivo')
                    ->modalDescription('Se asignará el Core Size seleccionado a las muestras del barreno.')
                    ->action(function (Collection $records, array $data) {
                        $scope = $data['scope'] ?? 'range';
                        $coreSize = $data['core_size'];
                        $barrenoId = $this->selectedBarrenoId;

                        $query = DrillHoleSample::where('barreno_id', $barrenoId)
                            ->where('is_archived', false)
                            ->whereDoesntHave('workOrder', fn($q) => $q->where('sent_to_lab', true)->orWhereHas('drillHoleSamples', fn($s) => $s->where('is_archived', true)));

                        $targetIds = [];
                        if ($scope === 'all') {
                            $targetIds = (clone $query)->pluck('id')->all();
                        } elseif ($scope === 'single') {
                            $start = trim((string) ($data['sample_start'] ?? ''));
                            $targetIds = (clone $query)
                                ->where('sample_number', $start)
                                ->pluck('id')
                                ->all();
                        } else {
                            $selectedIds = $records->pluck('id')->toArray();
                            if (!empty($selectedIds)) {
                                $targetIds = (clone $query)
                                    ->whereIn('id', $selectedIds)
                                    ->pluck('id')
                                    ->all();
                            }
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

                        $this->flushCachedTableRecords();

                        Notification::make()
                            ->title('Core Size asignado')
                            ->body("Core Size {$coreSize} asignado a {$updatedCount} muestra(s) del barreno.")
                            ->success()
                            ->send();
                    }),

                BulkAction::make('assignWorkOrder')
                    ->label('Asignar Work Order')
                    ->icon('heroicon-o-briefcase')
                    ->form(fn () => [
                        $this->getWorkOrderSelectField(),
                    ])
                    ->action(function (Collection $records, array $data) {
                        $targetIds = $records->pluck('id')->all();
                        $this->executeWorkOrderAssignment($targetIds, (int) $data['work_order_id']);
                    })
                    ->deselectRecordsAfterCompletion(),
            ]);
    }

    protected function getWorkOrderSelectField(): Select
    {
        $barrenoId = $this->selectedBarrenoId;

        return Select::make('work_order_id')
            ->label('Work Order')
            ->options(function () use ($barrenoId) {
                $sedeId = DrillHole::resolveSedeIdById($barrenoId);

                $query = WorkOrder::query()
                    ->select(['id', 'work_order_code', 'samples_quantity']);

                if ($sedeId) {
                    $query->where(function ($q) use ($sedeId, $barrenoId) {
                        $q->where('sede_id', $sedeId);
                        if ($barrenoId) {
                            $q->orWhereHas('drillHoleSamples', fn ($sq) => $sq->where('barreno_id', $barrenoId));
                        }
                    });
                }

                // Descartar de inmediato WOs ya enviadas al laboratorio (filtro indexado rápido)
                $query->where(function ($q) {
                    $q->where('sent_to_lab', false)->orWhereNull('sent_to_lab');
                });

                // Solo WOs que NO tienen muestras archivadas
                $query->whereDoesntHave('drillHoleSamples', fn($q) => $q->where('is_archived', true));

                // Solo mostrar WOs vacías o que pertenezcan a este mismo barreno
                if ($barrenoId) {
                    $query->whereDoesntHave('drillHoleSamples', fn($q) => $q->where('barreno_id', '!=', $barrenoId));
                }

                return $query->orderByDesc('id')
                    ->get()
                    ->mapWithKeys(
                        fn($wo) => [$wo->id => "{$wo->work_order_code} (muestras: {$wo->samples_quantity})"]
                    );
            })
            ->searchable()
            ->required()
            ->createOptionForm([
                TextInput::make('work_order_code')
                    ->label('Código de nueva Work Order (6 dígitos)')
                    ->required()
                    ->numeric()
                    ->length(6)
                    ->rules(['digits:6'])
                    ->unique('work_orders', 'work_order_code')
                    ->placeholder('Ej: 260801'),
            ])
            ->createOptionAction(function (TableAction $action) use ($barrenoId) {
                return $action->beforeFormFilled(function (TableAction $action) use ($barrenoId): void {
                    if (DrillHole::resolveSedeIdById($barrenoId) === null) {
                        $this->notifyMissingBarrenoSede($barrenoId);
                        $action->halt();
                    }
                });
            })
            ->createOptionUsing(function (array $data) use ($barrenoId) {
                $sedeId = DrillHole::resolveSedeIdById($barrenoId);

                if ($sedeId === null) {
                    $this->notifyMissingBarrenoSede($barrenoId);
                    throw new \Filament\Support\Exceptions\Halt();
                }

                $wo = WorkOrder::create([
                    'work_order_code'  => trim($data['work_order_code']),
                    'sede_id'          => $sedeId,
                    'samples_quantity' => 0,
                ]);
                return $wo->id;
            });
    }

    protected function notifyMissingBarrenoSede(?int $barrenoId): void
    {
        $notification = Notification::make()
            ->title('Distrito requerido en el barreno')
            ->body('Este barreno no tiene un Distrito asignado ni muestras con proyecto para determinarlo. Agrega el Distrito al barreno antes de crear una nueva Work Order.')
            ->danger()
            ->persistent();

        if ($barrenoId) {
            $barreno = DrillHole::find($barrenoId);
            if ($barreno && \App\Filament\Resources\DrillHoles\DrillHoleResource::canEdit($barreno)) {
                $notification->actions([
                    TableAction::make('editar_barreno')
                        ->label('Editar Barreno')
                        ->url(\App\Filament\Resources\DrillHoles\DrillHoleResource::getUrl('edit', ['record' => $barreno]))
                        ->button(),
                ]);
            }
        }

        $notification->send();
    }

    protected function executeWorkOrderAssignment(array $targetIds, int $workOrderId): void
    {
        $barrenoId = $this->selectedBarrenoId;
        $targetIds = array_values(array_unique(array_filter($targetIds)));

        if (empty($targetIds)) {
            \Filament\Notifications\Notification::make()
                ->title('Sin muestras coincidentes')
                ->body('No se encontraron muestras en el criterio o rango indicado.')
                ->warning()
                ->send();
            return;
        }

        // 1. Verificar en 1 consulta que ninguna muestra seleccionada pertenezca a una WO ya enviada
        $hasLockedSamples = DrillHoleSample::whereIn('id', $targetIds)
            ->where(function ($q) {
                $q->where('is_archived', true)
                  ->orWhereHas('workOrder', fn($wq) => $wq->where('sent_to_lab', true));
            })
            ->exists();

        if ($hasLockedSamples) {
            \Filament\Notifications\Notification::make()
                ->title('Operación no permitida')
                ->body('Una o más muestras seleccionadas ya pertenecen a una Work Order enviada al laboratorio y no pueden reasignarse.')
                ->danger()
                ->send();
            return;
        }

        $workOrder = WorkOrder::find($workOrderId);

        if (!$workOrder) {
            \Filament\Notifications\Notification::make()
                ->title('Work Order no encontrada')
                ->danger()
                ->send();
            return;
        }

        // 2. Verificar que la WO destino no esté enviada al laboratorio
        if ($workOrder->isSent()) {
            \Filament\Notifications\Notification::make()
                ->title('Work Order bloqueada')
                ->body("La Work Order {$workOrder->work_order_code} ya fue enviada al laboratorio y no puede recibir más muestras.")
                ->danger()
                ->send();
            return;
        }

        // 3. Si tiene muestras, verificar que todas sean del mismo barreno
        if ($workOrder->samples_quantity > 0 && $barrenoId) {
            $allSameBarreno = DrillHoleSample::where('work_order_id', $workOrder->id)
                ->where('barreno_id', '!=', $barrenoId)
                ->doesntExist();

            if (!$allSameBarreno) {
                \Filament\Notifications\Notification::make()
                    ->title('Work Order no disponible')
                    ->body('Esta Work Order ya tiene muestras de otros barrenos.')
                    ->warning()
                    ->send();
                return;
            }
        }

        // 4. Validar en 1 consulta que todas las muestras seleccionadas tengan Core Size capturado
        $barrenoCoreSize = $this->barreno?->core_size
            ?? ($barrenoId ? DrillHole::where('id', $barrenoId)->value('core_size') : null);

        if (empty($barrenoCoreSize)) {
            $missingCoreSizeQuery = DrillHoleSample::whereIn('id', $targetIds)
                ->eligibleForCoreSize()
                ->where(function ($q) {
                    $q->whereNull('core_size')->orWhere('core_size', '');
                });

            $missingCount = (clone $missingCoreSizeQuery)->count();
            if ($missingCount > 0) {
                $sampleNumbers = (clone $missingCoreSizeQuery)
                    ->orderBy('sample_number', 'asc')
                    ->limit(5)
                    ->pluck('sample_number')
                    ->implode(', ');

                \Filament\Notifications\Notification::make()
                    ->title('Core Size requerido')
                    ->body("No se puede asignar la Work Order porque {$missingCount} muestra(s) no tienen Core Size asignado ({$sampleNumbers}...). Por favor asigna el Core Size antes de continuar.")
                    ->danger()
                    ->send();
                return;
            }
        }

        // 5. Actualización masiva atómica y recálculo de conteos
        DB::transaction(function () use ($targetIds, $workOrder) {
            $previousWoIds = DrillHoleSample::whereIn('id', $targetIds)
                ->whereNotNull('work_order_id')
                ->distinct()
                ->pluck('work_order_id');

            DrillHoleSample::whereIn('id', $targetIds)
                ->update(['work_order_id' => $workOrder->id]);

            $affectedWoIds = $previousWoIds->push($workOrder->id)->unique()->filter()->values();
            foreach ($affectedWoIds as $woIdToUpdate) {
                $this->recalcularWO((int) $woIdToUpdate);
            }
        });

        $this->cachedBarrenoMetrics = null;
        $this->cachedIntervalIssues = null;
        $this->flushCachedTableRecords();

        $assignedCount = count($targetIds);
        \Filament\Notifications\Notification::make()
            ->title('Work Order asignada')
            ->body("La orden {$workOrder->work_order_code} fue asignada a {$assignedCount} muestras.")
            ->success()
            ->send();
    }

    /**
     * Recalcula el samples_quantity de una Work Order.
     */
    private function recalcularWO(int $woId): void
    {
        $count = DrillHoleSample::where('work_order_id', $woId)->count();
        WorkOrder::where('id', $woId)->update(['samples_quantity' => $count]);
    }

    protected function generateZpl($records)
    {
        $zplCodes = [];
        foreach ($records as $record) {
            $woCode = $record->workOrder ? $record->workOrder->work_order_code : 'N/A';
            $proyecto = $record->proyecto ? $record->proyecto->nombre : 'N/A';
            $zplCodes[] = "^XA\n^FO50,50^A0N,50,50^FDProyecto: {$proyecto}^FS\n^FO50,120^A0N,50,50^FDWO: {$woCode}^FS\n^FO50,190^A0N,50,50^FDMuestra: {$record->sample_number}^FS\n^FO50,260^BQN,2,5^FDQA,{$record->qr_token}^FS\n^XZ";
        }

        $allZpl = implode("\n", $zplCodes);

        return response()->streamDownload(function () use ($allZpl) {
            echo $allZpl;
        }, 'etiquetas_' . time() . '.zpl');
    }

    protected ?array $cachedBarrenoMetrics = null;

    protected ?array $cachedIntervalIssues = null;

    /**
     * Detecta en una sola pasada lineal los traslapes y GAPs sin validar del barreno actual.
     *
     * @return array{
     *     overlaps_count: int,
     *     gaps_count: int,
     *     overlap_sample_ids: list<int>,
     *     gap_sample_ids: list<int>,
     *     all_issue_ids: list<int>,
     *     has_trailing_gap: bool,
     * }
     */
    protected function getBarrenoIntervalIssues(): array
    {
        if ($this->cachedIntervalIssues !== null) {
            return $this->cachedIntervalIssues;
        }

        if (!$this->selectedBarrenoId) {
            return $this->cachedIntervalIssues = [
                'overlaps_count'     => 0,
                'gaps_count'         => 0,
                'overlap_sample_ids' => [],
                'gap_sample_ids'     => [],
                'all_issue_ids'      => [],
                'has_trailing_gap'   => false,
            ];
        }

        $barreno = $this->barreno ?? DrillHole::select(['id', 'start_depth', 'max_depth'])->find($this->selectedBarrenoId);
        $startDepth = (float) ($barreno?->start_depth ?? 0.0);
        $maxDepth = $barreno?->max_depth !== null ? (float) $barreno->max_depth : null;

        $samples = DrillHoleSample::query()
            ->where('barreno_id', $this->selectedBarrenoId)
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
            ->orderBy('from_depth', 'asc')
            ->orderBy('id', 'asc')
            ->get(['id', 'sample_number', 'from_depth', 'to_depth']);

        $gapValidations = DrillHoleGapValidation::where('barreno_id', $this->selectedBarrenoId)
            ->get(['from_depth', 'to_depth']);

        $overlapsCount = 0;
        $gapsCount = 0;
        $overlapIds = [];
        $gapIds = [];
        $hasTrailingGap = false;

        $maxTo = $startDepth;
        $maxToSample = null;

        foreach ($samples as $sample) {
            $from = (float) $sample->from_depth;
            $to = (float) $sample->to_depth;

            if ($from >= $to) {
                $overlapsCount++;
                $overlapIds[] = (int) $sample->id;
            } elseif ($maxToSample !== null && $from < ($maxTo - 0.001)) {
                $overlapsCount++;
                $overlapIds[] = (int) $sample->id;
                $overlapIds[] = (int) $maxToSample->id;
            } elseif ($maxToSample === null && $from < ($startDepth - 0.001)) {
                $overlapsCount++;
                $overlapIds[] = (int) $sample->id;
            } elseif (round($from - $maxTo, 3) > 0.011) {
                $isValidated = $gapValidations->contains(function ($gv) use ($maxTo, $from) {
                    return ((float) $gv->from_depth <= $maxTo + 0.01)
                        && ((float) $gv->to_depth >= $from - 0.01);
                });

                if (!$isValidated) {
                    $gapsCount++;
                    $gapIds[] = (int) $sample->id;
                }
            }

            if ($maxToSample === null || $to > $maxTo) {
                $maxTo = $to;
                $maxToSample = $sample;
            }
        }

        if ($maxDepth !== null && $maxDepth > 0 && $maxToSample !== null && round($maxDepth - $maxTo, 3) > 0.011) {
            $isTrailingValidated = $gapValidations->contains(function ($gv) use ($maxTo, $maxDepth) {
                return ((float) $gv->from_depth <= $maxTo + 0.01)
                    && ((float) $gv->to_depth >= $maxDepth - 0.01);
            });

            if (!$isTrailingValidated) {
                $hasTrailingGap = true;
                $gapsCount++;
                $gapIds[] = (int) $maxToSample->id;
            }
        }

        $overlapIds = array_values(array_unique($overlapIds));
        $gapIds = array_values(array_unique($gapIds));
        $allIssueIds = array_values(array_unique(array_merge($overlapIds, $gapIds)));

        return $this->cachedIntervalIssues = [
            'overlaps_count'     => $overlapsCount,
            'gaps_count'         => $gapsCount,
            'overlap_sample_ids' => $overlapIds,
            'gap_sample_ids'     => $gapIds,
            'all_issue_ids'      => $allIssueIds,
            'has_trailing_gap'   => $hasTrailingGap,
        ];
    }

    /**
     * Consolidar consultas de métricas del barreno en una sola consulta SQL optimizada.
     */
    protected function getBarrenoMetrics(): array
    {
        if ($this->cachedBarrenoMetrics !== null) {
            return $this->cachedBarrenoMetrics;
        }

        if (!$this->selectedBarrenoId) {
            return $this->cachedBarrenoMetrics = [
                'total' => 0,
                'estandares' => 0,
                'blancos' => 0,
                'duplicados' => 0,
                'pending_qc' => 0,
                'missing_weight' => 0,
                'missing_std_weight' => 0,
            ];
        }

        $row = DrillHoleSample::where('barreno_id', $this->selectedBarrenoId)
            ->selectRaw("
                COUNT(*) as total,
                SUM(CASE WHEN control_type = 'Standard' THEN 1 ELSE 0 END) as estandares,
                SUM(CASE WHEN control_type LIKE 'BLANK%' THEN 1 ELSE 0 END) as blancos,
                SUM(CASE WHEN control_type = 'Duplicate' THEN 1 ELSE 0 END) as duplicados,
                SUM(CASE WHEN UPPER(TRIM(sample_type)) = 'CONTROL'
                         AND duplicate_sample_id IS NULL
                         AND (control_type IS NULL OR UPPER(control_type) NOT LIKE '%DUP%')
                         AND (SELECT COUNT(*) FROM qc_sample_photos WHERE qc_sample_photos.drill_hole_sample_id = drill_hole_samples.id) < 2
                    THEN 1 ELSE 0 END) as pending_qc,
                SUM(CASE WHEN weight IS NULL THEN 1 ELSE 0 END) as missing_weight,
                SUM(CASE WHEN weight IS NULL
                         AND (
                             standard_sample_id IS NOT NULL
                             OR UPPER(TRIM(COALESCE(control_type, ''))) LIKE '%STAND%'
                             OR UPPER(TRIM(COALESCE(control_type, ''))) LIKE 'STD-%'
                             OR UPPER(TRIM(COALESCE(control_type, ''))) IN ('ESTANDAR', 'ESTÁNDAR')
                         )
                    THEN 1 ELSE 0 END) as missing_std_weight
            ")
            ->first();

        return $this->cachedBarrenoMetrics = [
            'total' => (int) ($row?->total ?? 0),
            'estandares' => (int) ($row?->estandares ?? 0),
            'blancos' => (int) ($row?->blancos ?? 0),
            'duplicados' => (int) ($row?->duplicados ?? 0),
            'pending_qc' => (int) ($row?->pending_qc ?? 0),
            'missing_weight' => (int) ($row?->missing_weight ?? 0),
            'missing_std_weight' => (int) ($row?->missing_std_weight ?? 0),
        ];
    }

    // Calculators for Widgets
    public function getTotalMuestrasProperty(): int
    {
        return $this->getBarrenoMetrics()['total'];
    }

    public function getTotalEstandaresProperty(): int
    {
        return $this->getBarrenoMetrics()['estandares'];
    }

    public function getTotalBlancosProperty(): int
    {
        return $this->getBarrenoMetrics()['blancos'];
    }

    public function getTotalDuplicadosProperty(): int
    {
        return $this->getBarrenoMetrics()['duplicados'];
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

    public function getPendingQcPhotosCountProperty(): int
    {
        return $this->getBarrenoMetrics()['pending_qc'];
    }

    public function getMissingWeightCountProperty(): int
    {
        return $this->getBarrenoMetrics()['missing_weight'];
    }

    public function getMissingStdWeightCountProperty(): int
    {
        return $this->getBarrenoMetrics()['missing_std_weight'];
    }

    /**
     * Genera los atributos data-* para el input inline de peso sin disparar lazy-loading.
     *
     * @return array<string, string>
     */
    protected static function buildWeightInputAttributes(DrillHoleSample $record): array
    {
        $isStd = $record->isStandard();

        if ($isStd) {
            $controlLabel = ($record->relationLoaded('standardSample') && $record->standardSample)
                ? 'STD-' . $record->standardSample->standard_name
                : 'STD';
        } elseif ($record->isDuplicate()) {
            $controlLabel = 'DUP';
        } elseif ($record->isBlank()) {
            $controlLabel = strtoupper(trim((string) $record->control_type)) ?: 'BLANK';
        } else {
            $controlLabel = '';
        }

        return [
            'data-weight-input'  => '1',
            'data-sample-id'     => (string) ($record->id ?? ''),
            'data-sample-number' => (string) ($record->sample_number ?? ''),
            'data-wo-id'         => (string) ($record->work_order_id ?? ''),
            'data-wo-code'       => (string) ($record->relationLoaded('workOrder') ? ($record->workOrder?->work_order_code ?? '') : ''),
            'data-is-std'        => $isStd ? '1' : '0',
            'data-control-label' => $controlLabel,
        ];
    }

    public bool $pendingTableRefreshAfterModalClose = false;

    protected static array $orderedSampleIdsCache = [];

    #[On('qc-photos-updated')]
    public function onQcPhotosUpdated(): void
    {
        $this->cachedBarrenoMetrics = null;
        $this->cachedIntervalIssues = null;
        $this->flushCachedTableRecords();
        if (! empty($this->mountedActions)) {
            $this->pendingTableRefreshAfterModalClose = true;
        }
    }

    public function mountAction(string $name, array $arguments = [], array $context = []): mixed
    {
        if (($context['table'] ?? false) && ! empty($this->mountedActions)) {
            $this->mountedActions = [];
            $this->cachedMountedActions = null;

            foreach (array_keys($this->cachedSchemas ?? []) as $schemaName) {
                if (str_starts_with((string) $schemaName, 'mountedActionSchema')) {
                    unset($this->cachedSchemas[$schemaName]);
                }
            }

            $this->table = $this->table($this->makeTable());
        }

        return parent::mountAction($name, $arguments, $context);
    }

    public function replaceMountedAction(string $name, array $arguments = [], array $context = []): void
    {
        if ($context['table'] ?? false) {
            $this->table = $this->table($this->makeTable());
        }

        parent::replaceMountedAction($name, $arguments, $context);
    }

    public function unmountAction(bool $canCancelParentActions = true): void
    {
        parent::unmountAction($canCancelParentActions);

        if (! empty($this->mountedActions)) {
            return;
        }

        if ($this->pendingTableRefreshAfterModalClose) {
            $this->pendingTableRefreshAfterModalClose = false;

            return;
        }

        if (! $canCancelParentActions) {
            $hookClass = \Filament\Support\Livewire\Partials\PartialsComponentHook::class;
            if (class_exists($hookClass) && method_exists($hookClass, 'skipPartialRender')) {
                app($hookClass)->skipPartialRender($this);
            }
        }
    }

    public function navigateEditSample(int|string $targetSampleId): void
    {
        $this->replaceMountedAction('edit', context: [
            'table' => true,
            'recordKey' => (string) $targetSampleId,
        ]);
    }

    public static function getOrderedBarrenoSampleIds(int $barrenoId): array
    {
        if (isset(static::$orderedSampleIdsCache[$barrenoId])) {
            return static::$orderedSampleIdsCache[$barrenoId];
        }

        return static::$orderedSampleIdsCache[$barrenoId] = DrillHoleSample::where('barreno_id', $barrenoId)
            ->orderByRaw('CASE WHEN from_depth IS NULL THEN 1 ELSE 0 END, from_depth ASC, id ASC')
            ->pluck('id')
            ->toArray();
    }

    /**
     * Si la combinación actual de from/to/sample_length implica "baja recuperación"
     * y el campo de comentarios está vacío, lo autocompleta con el texto estándar.
     * No sobrescribe un comentario ya escrito por el usuario.
     */
    public static function maybeAutofillLowRecoveryComment(Get $get, Set $set): void
    {
        $from = is_numeric($get('from_depth')) ? (float) $get('from_depth') : null;
        $to = is_numeric($get('to_depth')) ? (float) $get('to_depth') : null;
        $sl = is_numeric($get('sample_length')) ? (float) $get('sample_length') : null;

        if ($from === null || $to === null || $to <= $from || $sl === null) {
            return;
        }

        $length = round($to - $from, 2);

        if (DrillHoleSample::isLowRecovery($length, $sl)) {
            $current = (string) ($get('comentarios') ?? '');
            if (trim($current) === '') {
                $set('comentarios', DrillHoleSample::LOW_RECOVERY_COMMENT);
            }
        }
    }

    /**
     * Proyecta los intervalos de otras muestras del barreno (considerando cascada opcional)
     * y retorna aquellas que traslapan con [from, to].
     */
    protected static function findOverlappingSamples(
        DrillHoleSample $record,
        float $from,
        float $to,
        bool $cascadeSubsequent = false
    ): Collection {
        $cascadeDiff = ($cascadeSubsequent && $record->to_depth !== null)
            ? ($to - (float) $record->to_depth)
            : 0.0;

        $query = DrillHoleSample::where('barreno_id', $record->barreno_id)
            ->where('id', '!=', $record->id)
            ->whereNotNull('from_depth')
            ->whereNotNull('to_depth')
            ->select(['id', 'sample_number', 'from_depth', 'to_depth', 'work_order_id', 'is_archived']);

        if ($cascadeSubsequent && abs($cascadeDiff) > 0.0001) {
            $query->with('workOrder');
        }

        $origTo = $record->to_depth !== null ? (float) $record->to_depth : null;

        return $query->orderBy('from_depth')->get()->map(function ($other) use ($cascadeSubsequent, $cascadeDiff, $origTo) {
            $oFrom = (float) $other->from_depth;
            $oTo = (float) $other->to_depth;

            if ($cascadeSubsequent && $origTo !== null && abs($cascadeDiff) > 0.0001 && $oFrom >= ($origTo - 0.0001) && !$other->isSent()) {
                $other = clone $other;
                $other->from_depth = round($oFrom + $cascadeDiff, 2);
                $other->to_depth = round($oTo + $cascadeDiff, 2);
            }

            return $other;
        })->filter(function ($other) use ($from, $to) {
            $oFrom = (float) $other->from_depth;
            $oTo = (float) $other->to_depth;
            return ($from < $oTo - 0.001) && ($to > $oFrom + 0.001);
        })->values();
    }

    public static function evaluateSampleInterval(
        DrillHoleSample $record,
        mixed $fromVal,
        mixed $toVal,
        mixed $recupVal = null,
        mixed $weightVal = null,
        mixed $commentsVal = null,
        bool $allowOverlap = false,
        bool $cascadeSubsequent = false
    ): array {
        $result = [
            'is_valid' => true,
            'length' => 0.0,
            'errors' => [],
            'warnings' => [],
            'info' => [],
            'prev_sample' => null,
            'next_sample' => null,
        ];

        if (static::isControlRecord($record)) {
            $result['info'][] = 'Muestra de Control QA/QC (no requiere intervalos de perforación).';
            return $result;
        }

        $from = is_numeric($fromVal) ? (float) $fromVal : null;
        $to = is_numeric($toVal) ? (float) $toVal : null;
        $recup = is_numeric($recupVal) ? (float) $recupVal : null;
        $weight = is_numeric($weightVal) ? (float) $weightVal : null;

        if ($from === null || $to === null) {
            $result['errors'][] = 'Los campos Desde (FROM) y Hasta (TO) son obligatorios.';
            $result['is_valid'] = false;
            return $result;
        }

        if ($from < 0) {
            $result['errors'][] = "La profundidad 'Desde' ({$from} m) no puede ser negativa.";
        }

        if ($from >= $to) {
            $result['errors'][] = "La profundidad 'Desde' ({$from} m) debe ser estrictamente menor que 'Hasta' ({$to} m).";
        }

        $length = round($to - $from, 2);
        $result['length'] = $length;

        if ($length > 0 && $recup !== null && $recup > $length + 0.001) {
            $result['errors'][] = "La recuperación ({$recup} m) no puede exceder la longitud del tramo ({$length} m).";
        } elseif ($length > 0 && DrillHoleSample::isLowRecovery($length, $recup)) {
            $comments = is_string($commentsVal) ? trim($commentsVal) : '';
            if ($comments === '') {
                $result['errors'][] = "Baja recuperación detectada (Recuperación {$recup} m < Longitud {$length} m): el campo Comentarios no puede estar vacío (ej. 'baja recuperacion').";
            }
        }

        $barreno = $record->barreno ?: DrillHole::find($record->barreno_id);
        $startDepth = (float) ($barreno?->start_depth ?? 0.0);

        if ($from < $startDepth - 0.001) {
            $result['errors'][] = "La profundidad 'Desde' ({$from} m) es menor a la profundidad inicial del barreno ({$startDepth} m).";
        }

        if ($barreno?->max_depth !== null && (float)$barreno->max_depth > 0 && $to > (float)$barreno->max_depth + 0.001) {
            $result['errors'][] = "La profundidad 'Hasta' ({$to} m) excede la profundidad máxima del barreno ({$barreno->max_depth} m).";
        }

        // Obtener otras muestras del barreno con from/to definidos (proyectando cascada si aplica)
        $origTo = $record->to_depth !== null ? (float) $record->to_depth : null;
        $cascadeDiff = ($cascadeSubsequent && $origTo !== null) ? ($to - $origTo) : 0.0;
        $shouldProjectCascade = $cascadeSubsequent && $origTo !== null && abs($cascadeDiff) > 0.0001;

        $otherQuery = DrillHoleSample::where('barreno_id', $record->barreno_id)
            ->where('id', '!=', $record->id)
            ->whereNotNull('from_depth')
            ->whereNotNull('to_depth')
            ->select(['id', 'sample_number', 'from_depth', 'to_depth', 'work_order_id', 'is_archived'])
            ->orderBy('from_depth');

        if ($shouldProjectCascade) {
            $otherQuery->with('workOrder');
        }

        $cascadeExceededMaxDepth = false;
        $otherOriginals = $otherQuery->get()->map(function ($other) use ($shouldProjectCascade, $origTo, $cascadeDiff, $barreno, &$cascadeExceededMaxDepth) {
            $oFrom = (float) $other->from_depth;
            $oTo = (float) $other->to_depth;

            if ($shouldProjectCascade && $oFrom >= ($origTo - 0.0001) && !$other->isSent()) {
                $other = clone $other;
                $other->from_depth = round($oFrom + $cascadeDiff, 2);
                $other->to_depth = round($oTo + $cascadeDiff, 2);

                if ($barreno?->max_depth !== null && (float) $barreno->max_depth > 0 && (float) $other->to_depth > (float) $barreno->max_depth + 0.001) {
                    $cascadeExceededMaxDepth = true;
                }
            }

            return $other;
        });

        if ($cascadeExceededMaxDepth) {
            $result['warnings'][] = "El desplazamiento en cascada empujará muestras posteriores por encima de la profundidad máxima del barreno ({$barreno->max_depth} m).";
        }

        // 1. Detectar traslapes
        $overlapping = $otherOriginals->filter(function ($other) use ($from, $to) {
            $oFrom = (float) $other->from_depth;
            $oTo = (float) $other->to_depth;
            return ($from < $oTo - 0.001) && ($to > $oFrom + 0.001);
        });

        foreach ($overlapping as $overlap) {
            if ($allowOverlap) {
                $result['warnings'][] = "Traslape con muestra #{$overlap->sample_number} ({$overlap->from_depth}m - {$overlap->to_depth}m) — permitido al guardar por tu perfil; deberá corregirse antes de enviar al laboratorio.";
            } else {
                $result['errors'][] = "Traslape con muestra #{$overlap->sample_number} ({$overlap->from_depth}m - {$overlap->to_depth}m).";
            }
        }

        // 2. Detectar GAPs
        // Muestra anterior
        $prevSample = $otherOriginals->filter(fn($o) => (float)$o->to_depth <= $from + 0.001)->sortByDesc('to_depth')->first();
        $result['prev_sample'] = $prevSample;

        $gapValidations = DrillHoleGapValidation::where('barreno_id', $record->barreno_id)->get();

        if ($prevSample) {
            $gapBefore = round($from - (float)$prevSample->to_depth, 3);
            if ($gapBefore > 0.011) {
                $isValidated = $gapValidations->contains(function ($gv) use ($prevSample, $from) {
                    return ((float)$gv->from_depth <= (float)$prevSample->to_depth + 0.01) &&
                           ((float)$gv->to_depth >= $from - 0.01);
                });
                if (!$isValidated) {
                    $result['warnings'][] = "GAP de {$gapBefore} m detectado entre muestra anterior #{$prevSample->sample_number} ({$prevSample->to_depth}m) y este tramo ({$from}m) sin validar.";
                }
            }
        } else {
            // Es la primer muestra: verificar GAP inicial
            $gapInitial = round($from - $startDepth, 3);
            if ($gapInitial > 0.011) {
                $isValidated = $gapValidations->contains(function ($gv) use ($startDepth, $from) {
                    return ((float)$gv->from_depth <= $startDepth + 0.01) &&
                           ((float)$gv->to_depth >= $from - 0.01);
                });
                if (!$isValidated) {
                    $result['warnings'][] = "GAP inicial de {$gapInitial} m desde inicio ({$startDepth}m) hasta {$from}m sin validar.";
                }
            }
        }

        // Muestra posterior
        $nextSample = $otherOriginals->filter(fn($o) => (float)$o->from_depth >= $to - 0.001)->sortBy('from_depth')->first();
        $result['next_sample'] = $nextSample;

        if ($nextSample) {
            $gapAfter = round((float)$nextSample->from_depth - $to, 3);
            if ($gapAfter > 0.011) {
                $isValidatedNext = $gapValidations->contains(function ($gv) use ($to, $nextSample) {
                    return ((float)$gv->from_depth <= $to + 0.01) &&
                           ((float)$gv->to_depth >= (float)$nextSample->from_depth - 0.01);
                });
                if (!$isValidatedNext) {
                    $result['warnings'][] = "GAP de {$gapAfter} m detectado entre este tramo ({$to}m) y la siguiente muestra #{$nextSample->sample_number} ({$nextSample->from_depth}m) sin validar.";
                }
            }
        }

        // 3. Validación de peso
        if ($weight !== null && $weight > 0) {
            $settings = SampleSetting::getSettings();
            $minWeight = (float) ($settings->min_sample_weight ?? 0.50);
            $maxWeight = (float) ($settings->max_sample_weight ?? 15.00);

            if ($weight < $minWeight) {
                $result['warnings'][] = "El peso ({$weight} kg) es inferior al mínimo recomendado ({$minWeight} kg).";
            } elseif ($weight > $maxWeight) {
                $result['warnings'][] = "El peso ({$weight} kg) supera el máximo recomendado ({$maxWeight} kg).";
            }
        }

        if (!empty($result['errors'])) {
            $result['is_valid'] = false;
        } elseif (empty($result['warnings'])) {
            $result['info'][] = "✓ Intervalo continuo y coherente ({$length} m). Sin traslapes detectados.";
        }

        return $result;
    }

    public static function renderValidationLiveStatusHtml(array $eval): HtmlString
    {
        $html = '<div class="ac-modal-status-container" style="display: flex; flex-direction: column; gap: 0.5rem; margin-bottom: 0.75rem;">';

        if (!empty($eval['errors'])) {
            $html .= '<div class="ac-modal-status-box status-error" style="padding: 0.75rem; border-radius: 0.5rem; background-color: #fef2f2; border: 1px solid #fca5a5; color: #991b1b;">';
            $html .= '<div class="ac-modal-status-header" style="display: flex; align-items: center; gap: 0.5rem; font-weight: 700; text-transform: uppercase; font-size: 0.75rem; letter-spacing: 0.025em; color: #b91c1c;">';
            $html .= '<svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor" style="width: 16px; height: 16px; min-width: 16px; min-height: 16px; max-width: 16px; max-height: 16px; flex-shrink: 0; color: #dc2626;"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd"/></svg>';
            $html .= '<span>Errores detectados (Bloquean guardado)</span>';
            $html .= '</div>';
            $html .= '<ul class="ac-modal-status-list" style="margin-top: 0.375rem; margin-bottom: 0; padding-left: 1.25rem; list-style-type: disc; font-size: 0.75rem; color: #dc2626;">';
            foreach ($eval['errors'] as $err) {
                $html .= '<li>' . e($err) . '</li>';
            }
            $html .= '</ul>';
            $html .= '</div>';
        }

        if (!empty($eval['warnings'])) {
            $html .= '<div class="ac-modal-status-box status-warning" style="padding: 0.75rem; border-radius: 0.5rem; background-color: #fffbeb; border: 1px solid #fcd34d; color: #92400e;">';
            $html .= '<div class="ac-modal-status-header" style="display: flex; align-items: center; gap: 0.5rem; font-weight: 700; text-transform: uppercase; font-size: 0.75rem; letter-spacing: 0.025em; color: #b45309;">';
            $html .= '<svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor" style="width: 16px; height: 16px; min-width: 16px; min-height: 16px; max-width: 16px; max-height: 16px; flex-shrink: 0; color: #d97706;"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>';
            $html .= '<span>Avisos de Continuidad y GAP</span>';
            $html .= '</div>';
            $html .= '<ul class="ac-modal-status-list" style="margin-top: 0.375rem; margin-bottom: 0; padding-left: 1.25rem; list-style-type: disc; font-size: 0.75rem; color: #b45309;">';
            foreach ($eval['warnings'] as $warn) {
                $html .= '<li>' . e($warn) . '</li>';
            }
            $html .= '</ul>';
            $html .= '</div>';
        }

        if (empty($eval['errors']) && empty($eval['warnings']) && !empty($eval['info'])) {
            $html .= '<div class="ac-modal-status-box status-success" style="padding: 0.625rem 0.75rem; border-radius: 0.5rem; background-color: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46;">';
            $html .= '<div class="ac-modal-status-header" style="display: flex; align-items: center; gap: 0.5rem; font-weight: 600; font-size: 0.75rem; color: #047857;">';
            $html .= '<svg width="16" height="16" viewBox="0 0 20 20" fill="currentColor" style="width: 16px; height: 16px; min-width: 16px; min-height: 16px; max-width: 16px; max-height: 16px; flex-shrink: 0; color: #059669;"><path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/></svg>';
            $html .= '<span>' . e(implode(' ', $eval['info'])) . '</span>';
            $html .= '</div>';
            $html .= '</div>';
        }

        $html .= '</div>';

        return new HtmlString($html);
    }

    public static function renderNavigationHeaderHtml(DrillHoleSample $record): HtmlString
    {
        $allIds = static::getOrderedBarrenoSampleIds($record->barreno_id);
        $currentIndex = array_search($record->id, $allIds);
        $total = count($allIds);
        $currentIndexDisplay = $currentIndex !== false ? $currentIndex + 1 : 1;

        $isControl = static::isControlRecord($record);
        $typeLabel = $isControl ? 'Control QA/QC' : 'Original';
        if ($isControl && !empty($record->control_type)) {
            $typeLabel = 'Control (' . $record->control_type . ')';
        }
        $badgeClass = $isControl ? 'ac-badge-control' : 'ac-badge-original';
        $badgeInlineStyle = $isControl
            ? 'background-color: #fef3c7; color: #92400e; border: 1px solid #fde68a;'
            : 'background-color: #e0e7ff; color: #3730a3; border: 1px solid #c7d2fe;';

        $progressPct = $total > 0 ? round(($currentIndexDisplay / $total) * 100) : 0;

        $html = '
        <div class="ac-modal-nav-container" style="display: flex; align-items: center; justify-content: center; padding: 0.75rem 1rem; border-radius: 0.5rem; border: 1px solid #e2e8f0; background-color: rgba(248, 250, 252, 0.95); margin-bottom: 0.75rem; box-shadow: 0 1px 2px rgba(0, 0, 0, 0.05);">
            <div class="ac-modal-sample-center" style="text-align: center; width: 100%;">
                <div class="ac-modal-sample-counter" style="font-size: 0.75rem; font-weight: 700; color: #64748b; text-transform: uppercase; letter-spacing: 0.06em;">
                    MUESTRA ' . $currentIndexDisplay . ' DE ' . $total . ' (' . $progressPct . '%)
                </div>
                <div class="ac-modal-sample-details" style="display: flex; align-items: center; justify-content: center; gap: 0.625rem; margin-top: 0.25rem;">
                    <span class="ac-modal-sample-num" style="font-weight: 800; font-size: 1.1rem; color: #1e293b; letter-spacing: -0.01em;">#' . e($record->sample_number) . '</span>
                    <span class="ac-modal-sample-badge ' . $badgeClass . '" style="display: inline-block; padding: 0.15rem 0.6rem; font-size: 0.7rem; font-weight: 700; border-radius: 9999px; ' . $badgeInlineStyle . '">' . $typeLabel . '</span>
                </div>
            </div>
        </div>';

        return new HtmlString($html);
    }
}

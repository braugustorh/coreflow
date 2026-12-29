<?php

namespace App\Models\DrillFlow;

use App\Models\DrillHole;
use App\Models\Proyecto;
use App\Models\Sede;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class DfDrillHole extends Model
{
    use HasFactory;
    use LogsActivity;

    public const STATUS_LABELS = [
        'Prc' => 'En Proceso',
        'Com' => 'Completado (Target)',
        'Fin' => 'Finalizado',
        'Abd' => 'Abandonado',
        'Sby' => 'En Standby',
        'Plan' => 'Planeado',
    ];

    public const DRILLING_TYPE_LABELS = [
        'Con' => 'Convencional',
        'Dir' => 'Direccional',
        'Wed' => 'Cuña (Wedge)',
        'Hyd' => 'Hidrogeología',
        'Ree' => 'Re-entrada',
        'GT' => 'Geotécnico',
        'OC' => 'Orientado',
    ];

    protected $table = 'df_drill_holes';

    protected $fillable = [
        'contractor_id',
        'sede_id',
        'proyecto_id',
        'coreflow_drill_hole_id',
        'nombre_barreno',
        'drilling_type',
        'status',
        'start_depth',
        'current_depth',
        'planned_depth',
        'dip',
        'azimuth',
        'planilla',
        'is_child',
        'parent_id',
        'created_by',
    ];

    protected $attributes = [
        'drilling_type' => 'Con',
        'status' => 'Prc',
        'start_depth' => 0,
        'current_depth' => 0,
        'is_child' => false,
    ];

    protected function casts(): array
    {
        return [
            'start_depth' => 'decimal:2',
            'current_depth' => 'decimal:2',
            'planned_depth' => 'decimal:2',
            'dip' => 'decimal:2',
            'azimuth' => 'decimal:2',
            'is_child' => 'boolean',
        ];
    }

    public static function normalizeHoleName(string $name): string
    {
        return preg_replace('/\s+/', '', strtoupper(trim($name))) ?? strtoupper(trim($name));
    }

    protected static function booted(): void
    {
        static::saving(function (self $hole): void {
            if ($hole->nombre_barreno !== null) {
                $hole->nombre_barreno = self::normalizeHoleName((string) $hole->nombre_barreno);
            }

            if ($hole->parent_id !== null) {
                $hole->is_child = true;
            }

            if ((float) $hole->current_depth < (float) $hole->start_depth) {
                $hole->current_depth = $hole->start_depth;
            }
        });
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class, 'contractor_id');
    }

    public function sede(): BelongsTo
    {
        return $this->belongsTo(Sede::class, 'sede_id');
    }

    public function proyecto(): BelongsTo
    {
        return $this->belongsTo(Proyecto::class, 'proyecto_id');
    }

    public function coreflowDrillHole(): BelongsTo
    {
        return $this->belongsTo(DrillHole::class, 'coreflow_drill_hole_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function drillingRuns(): HasMany
    {
        return $this->hasMany(ShiftDrillingRun::class, 'df_drill_hole_id');
    }

    /**
     * Recalculates current_depth from non-casing drilling runs in active (non-rejected) reports.
     */
    public function recalculateCurrentDepth(): float
    {
        $maxToDepth = $this->drillingRuns()
            ->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING)
            ->whereHas('shiftReport', fn ($query) => $query->whereIn('status', [
                ShiftReport::STATUS_SUBMITTED,
                ShiftReport::STATUS_APPROVED,
            ]))
            ->max('to_depth');

        $depth = $maxToDepth !== null
            ? max((float) $maxToDepth, (float) $this->start_depth)
            : (float) $this->start_depth;

        $this->current_depth = round($depth, 2);
        $this->saveQuietly();

        return (float) $this->current_depth;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}

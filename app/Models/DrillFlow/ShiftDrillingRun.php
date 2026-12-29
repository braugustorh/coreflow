<?php

namespace App\Models\DrillFlow;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftDrillingRun extends Model
{
    use HasFactory;

    public const TYPE_DIAMANTE = 'diamante';

    public const TYPE_CASING = 'casing';

    public const TYPE_TRICONO = 'tricono';

    public const TYPE_OTRO = 'otro';

    public const TYPE_LABELS = [
        self::TYPE_DIAMANTE => 'Diamante',
        self::TYPE_CASING => 'Casing',
        self::TYPE_TRICONO => 'Tricono',
        self::TYPE_OTRO => 'Otro',
    ];

    public const DIAMETER_OPTIONS = [
        'PQ' => 'PQ',
        'HQ' => 'HQ',
        'HQ3' => 'HQ3',
        'NQ' => 'NQ',
        'NQ2' => 'NQ2',
        'BQ' => 'BQ',
        'PW' => 'PW (Casing)',
        'HW' => 'HW (Casing)',
        'NW' => 'NW (Casing)',
        'RC' => 'RC',
        'HTW' => 'HTW',
        'NTW' => 'NTW',
        'NTW3' => 'NTW3',
        'BTW' => 'BTW',
        'PTW' => 'PTW',
    ];

    protected $table = 'df_shift_drilling_runs';

    protected $fillable = [
        'shift_report_id',
        'df_drill_hole_id',
        'run_type',
        'diameter',
        'from_depth',
        'to_depth',
        'advance',
        'hole_condition',
        'water_return_pct',
        'barrel_type',
        'is_diameter_change',
    ];

    protected $attributes = [
        'run_type' => self::TYPE_DIAMANTE,
        'is_diameter_change' => false,
    ];

    protected function casts(): array
    {
        return [
            'from_depth' => 'decimal:2',
            'to_depth' => 'decimal:2',
            'advance' => 'decimal:2',
            'is_diameter_change' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $run): void {
            if ($run->from_depth !== null && $run->to_depth !== null) {
                $run->advance = round((float) $run->to_depth - (float) $run->from_depth, 2);
            }
        });
    }

    public function shiftReport(): BelongsTo
    {
        return $this->belongsTo(ShiftReport::class, 'shift_report_id');
    }

    public function drillHole(): BelongsTo
    {
        return $this->belongsTo(DfDrillHole::class, 'df_drill_hole_id');
    }
}

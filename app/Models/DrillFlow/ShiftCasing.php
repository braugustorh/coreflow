<?php

namespace App\Models\DrillFlow;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftCasing extends Model
{
    use HasFactory;

    protected $table = 'df_shift_casings';

    protected $fillable = [
        'shift_report_id',
        'df_drill_hole_id',
        'diameter',
        'from_depth',
        'to_depth',
        'total_length',
    ];

    protected function casts(): array
    {
        return [
            'from_depth' => 'decimal:2',
            'to_depth' => 'decimal:2',
            'total_length' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $casing): void {
            if ($casing->from_depth !== null && $casing->to_depth !== null) {
                $casing->total_length = round((float) $casing->to_depth - (float) $casing->from_depth, 2);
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

<?php

namespace App\Models\DrillFlow;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftBitUsage extends Model
{
    use HasFactory;

    public const STATUS_LABELS = [
        'nueva' => 'Nueva',
        'en_uso' => 'En Uso',
        'descartada' => 'Descartada',
    ];

    protected $table = 'df_shift_bit_usages';

    protected $fillable = [
        'shift_report_id',
        'consumable_id',
        'serial_number',
        'diameter',
        'from_depth',
        'to_depth',
        'total_meters',
        'status',
        'other_tools',
    ];

    protected function casts(): array
    {
        return [
            'from_depth' => 'decimal:2',
            'to_depth' => 'decimal:2',
            'total_meters' => 'decimal:2',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $usage): void {
            if ($usage->from_depth !== null && $usage->to_depth !== null) {
                $usage->total_meters = round((float) $usage->to_depth - (float) $usage->from_depth, 2);
            }
        });
    }

    public function shiftReport(): BelongsTo
    {
        return $this->belongsTo(ShiftReport::class, 'shift_report_id');
    }

    public function consumable(): BelongsTo
    {
        return $this->belongsTo(Consumable::class, 'consumable_id');
    }
}

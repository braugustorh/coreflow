<?php

namespace App\Models\DrillFlow;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftConsumable extends Model
{
    use HasFactory;

    protected $table = 'df_shift_consumables';

    protected $fillable = [
        'shift_report_id',
        'consumable_id',
        'quantity',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:2',
        ];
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

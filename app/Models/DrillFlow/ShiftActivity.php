<?php

namespace App\Models\DrillFlow;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftActivity extends Model
{
    use HasFactory;

    protected $table = 'df_shift_activities';

    protected $fillable = [
        'shift_report_id',
        'activity_id',
        'hours',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'hours' => 'decimal:2',
        ];
    }

    public function shiftReport(): BelongsTo
    {
        return $this->belongsTo(ShiftReport::class, 'shift_report_id');
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class, 'activity_id');
    }
}

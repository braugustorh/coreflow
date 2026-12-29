<?php

namespace App\Models\DrillFlow;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShiftCrewMember extends Model
{
    use HasFactory;

    public const ROLE_LABELS = [
        'supervisor' => 'Supervisor',
        'perforista' => 'Perforista',
        'ayudante' => 'Ayudante',
    ];

    protected $table = 'df_shift_crew';

    protected $fillable = [
        'shift_report_id',
        'role',
        'full_name',
        'hours',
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
}

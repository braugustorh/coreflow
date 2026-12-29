<?php

namespace App\Models\DrillFlow;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Machine extends Model
{
    use HasFactory;
    use LogsActivity;

    protected $table = 'df_machines';

    protected $fillable = [
        'contractor_id',
        'identifier',
        'model',
        'drilling_type',
        'is_active',
    ];

    protected $attributes = [
        'drilling_type' => 'DD',
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $machine): void {
            if ($machine->identifier !== null) {
                $machine->identifier = strtoupper(trim((string) $machine->identifier));
            }

            if ($machine->model !== null) {
                $machine->model = trim((string) $machine->model) ?: null;
            }
        });
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class, 'contractor_id');
    }

    public function shiftReports(): HasMany
    {
        return $this->hasMany(ShiftReport::class, 'machine_id');
    }

    public function getDisplayLabelAttribute(): string
    {
        return $this->model
            ? "{$this->identifier} ({$this->model})"
            : $this->identifier;
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}

<?php

namespace App\Models\DrillFlow;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Contractor extends Model
{
    use HasFactory;
    use LogsActivity;

    public const SHIFT_HOURS_FLEXIBLE = 'flexible_12_14';

    public const SHIFT_HOURS_EXACT_12 = 'exact_12';

    public const SHIFT_HOURS_EXACT_14 = 'exact_14';

    public const SHIFT_HOURS_SCHEME_LABELS = [
        self::SHIFT_HOURS_FLEXIBLE => 'Flexible (12 h o 14 h)',
        self::SHIFT_HOURS_EXACT_12 => 'Turno de 12 h exactas',
        self::SHIFT_HOURS_EXACT_14 => 'Turno de 14 h exactas',
    ];

    protected $table = 'df_contractors';

    protected $fillable = [
        'name',
        'code',
        'contact_name',
        'contact_email',
        'shift_hours_scheme',
        'is_active',
    ];

    protected $attributes = [
        'shift_hours_scheme' => self::SHIFT_HOURS_FLEXIBLE,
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
        static::saving(function (self $contractor): void {
            if ($contractor->code !== null) {
                $contractor->code = strtoupper(trim((string) $contractor->code));
            }
        });
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class, 'contractor_id');
    }

    public function machines(): HasMany
    {
        return $this->hasMany(Machine::class, 'contractor_id');
    }

    public function shiftReports(): HasMany
    {
        return $this->hasMany(ShiftReport::class, 'contractor_id');
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}

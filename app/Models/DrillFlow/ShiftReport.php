<?php

namespace App\Models\DrillFlow;

use App\Models\Proyecto;
use App\Models\Sede;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class ShiftReport extends Model
{
    use HasFactory;
    use LogsActivity;

    public const SHIFT_DIA = 'DIA';

    public const SHIFT_NOCHE = 'NOCHE';

    public const SHIFT_LABELS = [
        self::SHIFT_DIA => 'Día',
        self::SHIFT_NOCHE => 'Noche',
    ];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SUBMITTED = 'submitted';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_LABELS = [
        self::STATUS_DRAFT => 'Borrador',
        self::STATUS_SUBMITTED => 'Enviado',
        self::STATUS_APPROVED => 'Validado',
        self::STATUS_REJECTED => 'Rechazado',
    ];

    public const GALLONS_TO_M3 = 0.003785411784;

    public const REQUIRED_SHIFT_HOURS = 12.0;

    protected $table = 'df_shift_reports';

    protected $fillable = [
        'contractor_id',
        'sede_id',
        'proyecto_id',
        'machine_id',
        'report_date',
        'shift',
        'planilla',
        'dip',
        'azimuth',
        'flowmeter_start_gal',
        'flowmeter_end_gal',
        'flowmeter_total_gal',
        'flowmeter_start_m3',
        'flowmeter_end_m3',
        'flowmeter_total_m3',
        'diesel_liters',
        'shift_comments',
        'lost_equipment_notes',
        'gyro_surveys',
        'gyro_spt',
        'driller_name',
        'supervisor_name',
        'status',
        'submitted_at',
        'validated_by',
        'validated_at',
        'validation_notes',
        'created_by',
    ];

    protected $attributes = [
        'status' => self::STATUS_DRAFT,
        'diesel_liters' => 0,
    ];

    protected function casts(): array
    {
        return [
            'report_date' => 'date',
            'dip' => 'decimal:2',
            'azimuth' => 'decimal:2',
            'flowmeter_start_gal' => 'decimal:2',
            'flowmeter_end_gal' => 'decimal:2',
            'flowmeter_total_gal' => 'decimal:2',
            'flowmeter_start_m3' => 'decimal:3',
            'flowmeter_end_m3' => 'decimal:3',
            'flowmeter_total_m3' => 'decimal:3',
            'diesel_liters' => 'decimal:2',
            'submitted_at' => 'datetime',
            'validated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $report): void {
            if ($report->shift !== null) {
                $report->shift = strtoupper(trim((string) $report->shift));
            }

            if ($report->flowmeter_start_gal !== null && $report->flowmeter_end_gal !== null) {
                $startGal = (float) $report->flowmeter_start_gal;
                $endGal = (float) $report->flowmeter_end_gal;
                $totalGal = round($endGal - $startGal, 2);

                $report->flowmeter_total_gal = $totalGal;
                $report->flowmeter_start_m3 = round($startGal * self::GALLONS_TO_M3, 3);
                $report->flowmeter_end_m3 = round($endGal * self::GALLONS_TO_M3, 3);
                $report->flowmeter_total_m3 = round($totalGal * self::GALLONS_TO_M3, 3);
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

    public function machine(): BelongsTo
    {
        return $this->belongsTo(Machine::class, 'machine_id');
    }

    public function validator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'validated_by');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function drillingRuns(): HasMany
    {
        return $this->hasMany(ShiftDrillingRun::class, 'shift_report_id');
    }

    public function casings(): HasMany
    {
        return $this->hasMany(ShiftCasing::class, 'shift_report_id');
    }

    public function activities(): HasMany
    {
        return $this->hasMany(ShiftActivity::class, 'shift_report_id');
    }

    public function consumables(): HasMany
    {
        return $this->hasMany(ShiftConsumable::class, 'shift_report_id');
    }

    public function bitUsages(): HasMany
    {
        return $this->hasMany(ShiftBitUsage::class, 'shift_report_id');
    }

    public function crewMembers(): HasMany
    {
        return $this->hasMany(ShiftCrewMember::class, 'shift_report_id');
    }

    public function isEditableByContractor(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_REJECTED], true);
    }

    public function getShiftPriorityAttribute(): int
    {
        return match ($this->shift) {
            self::SHIFT_DIA => 1,
            self::SHIFT_NOCHE => 2,
            default => 3,
        };
    }

    public function getEffectiveShiftHoursAttribute(): float
    {
        return round((float) $this->activities()
            ->whereHas('activity', fn ($q) => $q->where('counts_toward_shift_hours', true))
            ->sum('hours'), 2);
    }

    public function getTotalReportedHoursAttribute(): float
    {
        return round((float) $this->activities()->sum('hours'), 2);
    }

    public function getInformativeHoursAttribute(): float
    {
        return round((float) $this->activities()
            ->whereHas('activity', fn ($q) => $q->where('counts_toward_shift_hours', false))
            ->sum('hours'), 2);
    }

    public function getTotalDrilledMetersAttribute(): float
    {
        return round((float) $this->drillingRuns()
            ->where('run_type', '!=', ShiftDrillingRun::TYPE_CASING)
            ->sum('advance'), 2);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}

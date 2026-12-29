<?php

namespace App\Models\DrillFlow;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Activity extends Model
{
    use HasFactory;

    public const CATEGORY_PERFORACION = 'perforacion';

    public const CATEGORY_CUNAS = 'cunas';

    public const CATEGORY_DIRECCIONAL = 'direccional';

    public const CATEGORY_GENERALES = 'generales';

    public const CATEGORY_LABELS = [
        self::CATEGORY_PERFORACION => 'Perforación',
        self::CATEGORY_CUNAS => 'Instalación de Cuñas',
        self::CATEGORY_DIRECCIONAL => 'Perforación Direccional',
        self::CATEGORY_GENERALES => 'Generales y Tiempos',
    ];

    protected $table = 'df_activities';

    protected $fillable = [
        'code',
        'name',
        'category',
        'counts_toward_shift_hours',
        'is_productive',
        'sort_order',
        'is_active',
    ];

    protected $attributes = [
        'counts_toward_shift_hours' => true,
        'is_productive' => false,
        'sort_order' => 0,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'counts_toward_shift_hours' => 'boolean',
            'is_productive' => 'boolean',
            'sort_order' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function shiftActivities(): HasMany
    {
        return $this->hasMany(ShiftActivity::class, 'activity_id');
    }

    public function getDisplayLabelAttribute(): string
    {
        return "[{$this->code}] {$this->name}";
    }
}

<?php

namespace App\Models\DrillFlow;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Consumable extends Model
{
    use HasFactory;
    use LogsActivity;

    public const CATEGORY_ADDITIVE = 'additive';

    public const CATEGORY_STEEL = 'steel';

    public const CATEGORY_FUEL = 'fuel';

    public const CATEGORY_OTHER = 'other';

    public const CATEGORY_LABELS = [
        self::CATEGORY_ADDITIVE => 'Aditivo / Lodo',
        self::CATEGORY_STEEL => 'Acero / Herramienta',
        self::CATEGORY_FUEL => 'Combustible',
        self::CATEGORY_OTHER => 'Otro Consumible',
    ];

    protected $table = 'df_consumables';

    protected $fillable = [
        'code',
        'name',
        'brand',
        'category',
        'subcategory',
        'presentation',
        'reference_cost_usd',
        'is_active',
    ];

    protected $attributes = [
        'category' => self::CATEGORY_ADDITIVE,
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'reference_cost_usd' => 'decimal:4',
            'is_active' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $consumable): void {
            if ($consumable->code !== null) {
                $consumable->code = strtoupper(trim((string) $consumable->code));
            }
        });
    }

    public function shiftConsumables(): HasMany
    {
        return $this->hasMany(ShiftConsumable::class, 'consumable_id');
    }

    public function getDisplayLabelAttribute(): string
    {
        $parts = [$this->name];

        if ($this->brand) {
            $parts[] = "({$this->brand})";
        }

        if ($this->presentation) {
            $parts[] = "— {$this->presentation}";
        }

        return implode(' ', $parts);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs();
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkOrderSackItem extends Model
{
    protected $guarded = [];

    protected $casts = [
        'sack_number' => 'integer',
        'position'    => 'integer',
    ];

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function sample(): BelongsTo
    {
        return $this->belongsTo(DrillHoleSample::class, 'drill_hole_sample_id');
    }

    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by');
    }
}

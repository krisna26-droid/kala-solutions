<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RateRestriction extends Model
{
    protected $fillable = [
        'tenant_id',
        'property_id',
        'rate_plan_id',
        'stay_date',
        'rate_override_minor',
        'min_los',
        'max_los',
        'closed_to_arrival',
        'closed_to_departure',
        'stop_sell',
    ];

    protected $casts = [
        'stay_date' => 'date',
        'rate_override_minor' => 'integer',
        'min_los' => 'integer',
        'max_los' => 'integer',
        'closed_to_arrival' => 'boolean',
        'closed_to_departure' => 'boolean',
        'stop_sell' => 'boolean',
    ];

    public function ratePlan(): BelongsTo
    {
        return $this->belongsTo(RatePlan::class);
    }
}

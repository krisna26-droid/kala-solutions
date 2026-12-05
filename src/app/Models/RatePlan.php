<?php

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class RatePlan extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'room_type_id',
        'code',
        'name',
        'meal_plan',
        'base_rate_minor',
        'base_occupancy',
        'extra_person_rate_minor',
        'is_active',
    ];

    protected $casts = [
        'base_rate_minor' => 'integer',
        'base_occupancy' => 'integer',
        'extra_person_rate_minor' => 'integer',
        'is_active' => 'boolean',
    ];

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }

    public function restrictions(): HasMany
    {
        return $this->hasMany(RateRestriction::class);
    }
}

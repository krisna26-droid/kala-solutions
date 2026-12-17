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
        'parent_rate_plan_id',
        'derived_type',
        'derived_value',
        'inherit_restrictions',
        'code',
        'name',
        'meal_plan',
        'base_rate_minor',
        'base_occupancy',
        'extra_person_rate_minor',
        'is_active',
        'booking_policy_id',
    ];

    protected $casts = [
        'base_rate_minor' => 'integer',
        'base_occupancy' => 'integer',
        'extra_person_rate_minor' => 'integer',
        'is_active' => 'boolean',
        'parent_rate_plan_id' => 'integer',
        'derived_value' => 'integer',
        'inherit_restrictions' => 'boolean',
    ];

    public const DERIVED_TYPES = ['percent', 'amount'];

    protected $attributes = [
        'inherit_restrictions' => true,
    ];

    public function roomType(): BelongsTo
    {
        return $this->belongsTo(RoomType::class);
    }

    public function restrictions(): HasMany
    {
        return $this->hasMany(RateRestriction::class);
    }

    /** The plan this one is priced from, when it is derived. */
    /** The plan's own booking policy; empty means the property default applies. */
    public function bookingPolicy(): BelongsTo
    {
        return $this->belongsTo(BookingPolicy::class);
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_rate_plan_id');
    }

    public function derivedPlans(): HasMany
    {
        return $this->hasMany(self::class, 'parent_rate_plan_id');
    }

    public function isDerived(): bool
    {
        return $this->parent_rate_plan_id !== null;
    }

    /** This plan's price for a night the parent sells at $parentMinor; never below zero. */
    public function deriveFrom(int $parentMinor): int
    {
        $value = (int) $this->derived_value;
        $price = $this->derived_type === 'percent'
            ? (int) round($parentMinor * (10000 + $value) / 10000)
            : $parentMinor + $value;

        return max(0, $price);
    }
}

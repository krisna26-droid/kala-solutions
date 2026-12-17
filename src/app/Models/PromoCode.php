<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** C8.2a: a promo code a guest can enter on the booking engine. */
class PromoCode extends Model
{
    use BelongsToTenant;

    public const TYPES = ['percent', 'amount'];

    protected $fillable = [
        'tenant_id',
        'property_id',
        'code',
        'name',
        'discount_type',
        'discount_value',
        'bookable_from',
        'bookable_until',
        'stay_from',
        'stay_until',
        'min_nights',
        'max_uses',
        'times_used',
        'rate_plan_ids',
        'is_active',
    ];

    protected $casts = [
        'discount_value' => 'integer',
        'bookable_from' => 'date',
        'bookable_until' => 'date',
        'stay_from' => 'date',
        'stay_until' => 'date',
        'min_nights' => 'integer',
        'max_uses' => 'integer',
        'times_used' => 'integer',
        'rate_plan_ids' => 'array',
        'is_active' => 'boolean',
    ];

    protected $attributes = [
        'times_used' => 0,
        'is_active' => true,
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /** Where the code stands on a business date: active, scheduled, expired, used_up or inactive. */
    public function statusOn(CarbonInterface $businessDate): string
    {
        $day = $businessDate->toDateString();

        return match (true) {
            ! $this->is_active => 'inactive',
            $this->max_uses !== null && $this->times_used >= $this->max_uses => 'used_up',
            $this->bookable_until !== null && $this->bookable_until->toDateString() < $day => 'expired',
            $this->bookable_from !== null && $this->bookable_from->toDateString() > $day => 'scheduled',
            default => 'active',
        };
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cancellation and no-show terms of a property. Each booking keeps a copy of the terms it was sold with
 * (reservations.policy_snapshot), so editing a policy only affects bookings made afterwards.
 */
class BookingPolicy extends Model
{
    use BelongsToTenant;

    public const PENALTY_TYPES = ['none', 'first_night', 'percent', 'full_stay'];

    /** What the booking engine collects when the guest books. "none" means pay at the property. */
    public const DEPOSIT_TYPES = ['none', 'first_night', 'percent', 'full_stay'];

    /** Fields safe to show to guests on the public booking engine. */
    public const PUBLIC_FIELDS = [
        'name',
        'description',
        'free_cancellation_days',
        'cancellation_penalty_type',
        'cancellation_penalty_percent',
        'no_show_penalty_type',
        'no_show_penalty_percent',
        'deposit_type',
        'deposit_percent',
    ];

    protected $fillable = [
        'tenant_id',
        'property_id',
        'name',
        'description',
        'free_cancellation_days',
        'cancellation_penalty_type',
        'cancellation_penalty_percent',
        'no_show_penalty_type',
        'no_show_penalty_percent',
        'deposit_type',
        'deposit_percent',
        'is_default',
    ];

    protected $casts = [
        'free_cancellation_days' => 'integer',
        'cancellation_penalty_percent' => 'integer',
        'no_show_penalty_percent' => 'integer',
        'deposit_percent' => 'integer',
        'is_default' => 'boolean',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public static function defaultFor(Property $property): ?self
    {
        return static::query()
            ->where('property_id', $property->id)
            ->where('is_default', true)
            ->orderByDesc('id')
            ->first();
    }

    /** @return array<string, mixed> */
    public function toSnapshot(): array
    {
        return [
            'policy_id' => $this->id,
            'name' => $this->name,
            'description' => $this->description,
            'free_cancellation_days' => $this->free_cancellation_days,
            'cancellation_penalty_type' => $this->cancellation_penalty_type,
            'cancellation_penalty_percent' => $this->cancellation_penalty_percent,
            'no_show_penalty_type' => $this->no_show_penalty_type,
            'no_show_penalty_percent' => $this->no_show_penalty_percent,
            'deposit_type' => $this->deposit_type ?? 'full_stay',
            'deposit_percent' => $this->deposit_percent,
        ];
    }
}

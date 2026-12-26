<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Reservation extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'confirmation_code',
        'primary_guest_id',
        'status',
        'check_in_date',
        'check_out_date',
        'adults',
        'children',
        'currency_code',
        'estimated_total_minor',
        'source',
        'market_segment_id',
        'allotment_id',
        'notes',
        'group_name',
        'booking_policy_id',
        'policy_snapshot',
        'promo_code_id',
        'promo_snapshot',
    ];

    protected $casts = [
        'check_in_date' => 'date',
        'check_out_date' => 'date',
        'estimated_total_minor' => 'integer',
        'adults' => 'integer',
        'children' => 'integer',
        'policy_snapshot' => 'array',
        'promo_snapshot' => 'array',
    ];

    /** Statuses of a stay that is over: nothing more will be charged for its nights. */
    public const ENDED_STATUSES = ['checked_out', 'cancelled', 'no_show'];

    /**
     * Whether every night of the stay is already on its folio, so its balance is what it really
     * owes: the stay is over, or the guest is in house on (or past) the departure day.
     */
    public function stayChargesComplete(\DateTimeInterface|string $businessDate): bool
    {
        if (in_array($this->status, self::ENDED_STATUSES, true)) {
            return true;
        }
        $day = \Carbon\CarbonImmutable::parse($businessDate)->startOfDay();

        return $this->status === 'checked_in' && ! $this->check_out_date->startOfDay()->greaterThan($day);
    }

    /** Nights of the stay that the night audit has still to post (0 once the stay is over). */
    public function nightsToPost(\DateTimeInterface|string $businessDate): int
    {
        if ($this->stayChargesComplete($businessDate)) {
            return 0;
        }
        $day = \Carbon\CarbonImmutable::parse($businessDate)->startOfDay();
        $from = \Carbon\CarbonImmutable::parse($this->check_in_date)->startOfDay()->max($day);

        return max(0, (int) $from->diffInDays(\Carbon\CarbonImmutable::parse($this->check_out_date)->startOfDay()));
    }

    /** Booking sources staff can pick; channel-specific sources (e.g. OTA codes) are kept as-is. */
    public const SOURCE_OPTIONS = ['direct', 'walk_in', 'phone', 'email', 'website', 'ota', 'agent', 'corporate'];

    public function allotment(): BelongsTo
    {
        return $this->belongsTo(Allotment::class);
    }

    public function marketSegment(): BelongsTo
    {
        return $this->belongsTo(MarketSegment::class);
    }

    public function primaryGuest(): BelongsTo
    {
        return $this->belongsTo(Guest::class, 'primary_guest_id');
    }

    public function reservationRooms(): HasMany
    {
        return $this->hasMany(ReservationRoom::class);
    }

    /** C8.2c: extras booked with the stay. */
    public function addons(): HasMany
    {
        return $this->hasMany(ReservationAddon::class);
    }

    public function reservationGuests(): HasMany
    {
        return $this->hasMany(ReservationGuest::class);
    }
}

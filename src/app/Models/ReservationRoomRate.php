<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Price a booked night was sold at, kept so later rate changes never change what the guest owes. */
class ReservationRoomRate extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'reservation_room_id',
        'stay_date',
        'rate_minor',
    ];

    protected $casts = [
        'stay_date' => 'date',
        'rate_minor' => 'integer',
    ];

    public function reservationRoom(): BelongsTo
    {
        return $this->belongsTo(ReservationRoom::class);
    }
}

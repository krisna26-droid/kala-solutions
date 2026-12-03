<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class RoomNight extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'room_id',
        'stay_date',
        'block_type',
        'reservation_room_id',
        'maintenance_ticket_id',
    ];

    protected $casts = [
        'stay_date' => 'date',
    ];

    public function reservationRoom(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ReservationRoom::class);
    }
}

<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class RoomTypeDailyInventory extends Model
{
    use BelongsToTenant;

    protected $table = 'room_type_daily_inventory';

    protected $fillable = [
        'tenant_id',
        'property_id',
        'room_type_id',
        'stay_date',
        'total_rooms',
        'ooo_rooms',
        'booked_count',
    ];

    protected $casts = [
        'stay_date' => 'date',
        'total_rooms' => 'integer',
        'ooo_rooms' => 'integer',
        'booked_count' => 'integer',
    ];
}

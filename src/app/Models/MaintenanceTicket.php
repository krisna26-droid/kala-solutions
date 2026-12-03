<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaintenanceTicket extends Model
{
    protected $fillable = [
        'tenant_id',
        'property_id',
        'room_id',
        'reported_by',
        'assigned_to',
        'title',
        'description',
        'priority',
        'status',
        'blocks_room',
        'ooo_start_date',
        'ooo_end_date',
        'resolved_at',
    ];

    protected $casts = [
        'blocks_room' => 'boolean',
        'ooo_start_date' => 'date',
        'ooo_end_date' => 'date',
        'resolved_at' => 'datetime',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}

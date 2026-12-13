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
        'resolved_by',
        'resolution_note',
    ];

    public const PRIORITIES = ['urgent', 'high', 'medium', 'low'];

    /** Tickets still to be worked on. */
    public const OPEN_STATUSES = ['open', 'in_progress'];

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

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}

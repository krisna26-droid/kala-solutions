<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HousekeepingTask extends Model
{
    use BelongsToTenant;

    /** Tasks still to be worked on; clean and inspected tasks are done. */
    public const OPEN_STATUSES = ['pending', 'in_progress'];

    protected $attributes = [
        'status' => 'pending',
    ];

    protected $fillable = [
        'tenant_id',
        'property_id',
        'room_id',
        'reservation_id',
        'business_date',
        'status',
        'assigned_to_user_id',
        'notes',
        'completed_at',
    ];

    protected $casts = [
        'business_date' => 'date',
        'completed_at' => 'datetime',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to_user_id');
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }
}

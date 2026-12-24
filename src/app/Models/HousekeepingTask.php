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

    public const DONE_STATUSES = ['clean', 'inspected'];

    /** The guest left: the room is made ready for the next one. */
    public const TYPE_TURNOVER = 'turnover';

    /** The guest stays on: the daily service of an occupied room. */
    public const TYPE_STAYOVER = 'stayover';

    /** Handed out by the desk. */
    public const TYPE_MANUAL = 'manual';

    public const TYPES = [self::TYPE_TURNOVER, self::TYPE_STAYOVER, self::TYPE_MANUAL];

    protected $attributes = [
        'status' => 'pending',
        'task_type' => self::TYPE_MANUAL,
    ];

    protected $fillable = [
        'tenant_id',
        'property_id',
        'room_id',
        'reservation_id',
        'task_type',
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

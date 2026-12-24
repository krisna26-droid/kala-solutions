<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/** One email sent (or tried) to a guest. */
class GuestEmail extends Model
{
    use BelongsToTenant;

    public const UPDATED_AT = null;

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /** The mail server only writes messages to its log: nothing reached the guest. */
    public const STATUS_LOG_ONLY = 'log_only';

    protected $fillable = [
        'tenant_id',
        'property_id',
        'reservation_id',
        'guest_id',
        'kind',
        'recipient',
        'subject',
        'status',
        'error',
        'sent_by',
    ];

    protected $casts = [
        'created_at' => 'datetime',
    ];
}

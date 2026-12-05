<?php

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class ChannelSyncLog extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'channel_connection_id',
        'direction',
        'external_event_id',
        'status',
        'payload_snapshot',
        'error_message',
        'processed_at',
    ];

    protected $casts = [
        'payload_snapshot' => 'array',
        'processed_at' => 'datetime',
    ];
}

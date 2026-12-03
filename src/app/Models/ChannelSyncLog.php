<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChannelSyncLog extends Model
{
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

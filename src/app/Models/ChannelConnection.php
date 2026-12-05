<?php

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ChannelConnection extends Model
{
    use BelongsToTenant;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'channel_code',
        'name',
        'credentials_encrypted',
        'webhook_secret_encrypted',
        'is_active',
        'last_synced_at',
    ];

    protected $hidden = [
        'credentials_encrypted',
        'webhook_secret_encrypted',
    ];

    protected $casts = [
        'webhook_secret_encrypted' => 'encrypted',
        'is_active' => 'boolean',
        'last_synced_at' => 'datetime',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(ChannelRoomMapping::class);
    }
}

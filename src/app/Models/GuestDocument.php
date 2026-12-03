<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GuestDocument extends Model
{
    protected $fillable = [
        'tenant_id',
        'property_id',
        'guest_id',
        'document_type',
        'storage_disk',
        'storage_path',
        'mime_type',
        'original_size_bytes',
        'sha256_hash',
        'expires_at',
        'purged_at',
    ];

    protected $casts = [
        'original_size_bytes' => 'integer',
        'expires_at' => 'datetime',
        'purged_at' => 'datetime',
    ];

    public function guest(): BelongsTo
    {
        return $this->belongsTo(Guest::class);
    }

    public function isPurged(): bool
    {
        return $this->purged_at !== null;
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApoaReport extends Model
{
    protected $fillable = [
        'tenant_id',
        'property_id',
        'report_date',
        'report_type',
        'foreign_guest_count',
        'payload_snapshot',
        'submitted_at',
    ];

    protected $casts = [
        'report_date' => 'date',
        'foreign_guest_count' => 'integer',
        'payload_snapshot' => 'array',
        'submitted_at' => 'datetime',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}

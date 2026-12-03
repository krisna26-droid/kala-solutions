<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentTransaction extends Model
{
    protected $fillable = [
        'tenant_id',
        'property_id',
        'folio_id',
        'provider',
        'external_reference',
        'provider_payment_id',
        'amount_minor',
        'currency',
        'status',
        'checkout_url',
        'expires_at',
        'paid_at',
        'metadata',
    ];

    protected $casts = [
        'amount_minor' => 'integer',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }
}

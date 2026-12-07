<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentRefund extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'tenant_id',
        'property_id',
        'payment_transaction_id',
        'provider',
        'reference_id',
        'provider_refund_id',
        'amount_minor',
        'currency',
        'reason',
        'status',
        'failure_code',
        'requested_by_user_id',
        'folio_entry_id',
        'succeeded_at',
        'metadata',
    ];

    protected $casts = [
        'amount_minor' => 'integer',
        'succeeded_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class, 'payment_transaction_id');
    }
}

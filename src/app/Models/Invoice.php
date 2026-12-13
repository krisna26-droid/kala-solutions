<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An issued invoice (C4.4): its number, who it is made out to and the document as it stood when
 * issued. Never edited; a mistake is voided with a reason and a new invoice is issued.
 */
class Invoice extends Model
{
    use BelongsToTenant;

    public const STATUS_ISSUED = 'issued';

    public const STATUS_VOID = 'void';

    protected $fillable = [
        'tenant_id',
        'property_id',
        'folio_id',
        'year',
        'sequence',
        'number',
        'status',
        'bill_to_type',
        'bill_to_name',
        'bill_to_address',
        'bill_to_tax_id',
        'bill_to_email',
        'currency_code',
        'total_minor',
        'paid_minor',
        'balance_minor',
        'document',
        'issued_at',
        'issued_by_user_id',
        'voided_at',
        'voided_by_user_id',
        'void_reason',
    ];

    protected $casts = [
        'year' => 'integer',
        'sequence' => 'integer',
        'total_minor' => 'integer',
        'paid_minor' => 'integer',
        'balance_minor' => 'integer',
        'document' => 'array',
        'issued_at' => 'datetime',
        'voided_at' => 'datetime',
    ];

    public function folio(): BelongsTo
    {
        return $this->belongsTo(Folio::class);
    }

    public function isVoid(): bool
    {
        return $this->status === self::STATUS_VOID;
    }
}

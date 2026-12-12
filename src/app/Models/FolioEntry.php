<?php

declare(strict_types=1);

namespace App\Models;

use App\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Strictly append-only financial ledger entry.
 * Updates and deletes are blocked at the model layer; corrections require a reversal entry.
 */
class FolioEntry extends Model
{
    use BelongsToTenant;

    /** Ledger lines that move guest money: payments (negative) and online refunds (positive). */
    /** Money in and out: payments and the refunds that hand part of them back. */
    public const PAYMENT_TYPES = ['payment_cash', 'payment_edc', 'payment_online', 'refund_online', 'refund_cash', 'refund_edc', 'refund_transfer'];

    /** How staff hand a guest's credit back at the property. */
    public const REFUND_METHODS = ['cash', 'edc', 'transfer'];

    public const UPDATED_AT = null;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'folio_id',
        'reservation_room_id',
        'catalog_item_id',
        'quantity',
        'business_date',
        'entry_type',
        'description',
        'amount_minor',
        'currency_code',
        'reversed_entry_id',
        'cash_shift_id',
        'idempotency_key',
        'posted_by_user_id',
        'reason',
    ];

    protected $casts = [
        'business_date' => 'date',
        'amount_minor' => 'integer',
    ];

    protected static function booted(): void
    {
        static::updating(static function (): void {
            throw new \RuntimeException('FolioEntry is append-only and cannot be updated. Post a reversal entry instead.');
        });

        static::deleting(static function (): void {
            throw new \RuntimeException('FolioEntry is append-only and cannot be deleted. Post a reversal entry instead.');
        });
    }

    public function folio(): BelongsTo
    {
        return $this->belongsTo(Folio::class);
    }
}

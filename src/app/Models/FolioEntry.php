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

    /**
     * Money in and out: payments and the refunds that hand part of them back. `payment_prior` is
     * money the guest paid before go-live in the system the booking was imported from: it counts
     * on the guest's folio but was never received here, so finance reports leave it out.
     */
    public const PAYMENT_TYPES = ['payment_cash', 'payment_edc', 'payment_online', 'payment_transfer', 'payment_ota', 'refund_online', 'refund_cash', 'refund_edc', 'refund_transfer', self::PRIOR_PAYMENT];

    public const PRIOR_PAYMENT = 'payment_prior';

    /** What a house account owed and was written off (complimentary, staff meals): not money received. */
    public const WRITE_OFF = 'write_off';

    /** Payments and refunds of money that went through this property's tills and accounts. */
    public static function receivedTypes(): array
    {
        return array_values(array_diff(self::PAYMENT_TYPES, [self::PRIOR_PAYMENT]));
    }

    /**
     * How staff record money taken at the property: cash (into the open shift), a card on the EDC,
     * a bank transfer into the hotel's account, or a payment an OTA or other third party collected
     * from the guest and pays out later.
     */
    public const PAYMENT_METHODS = ['cash', 'edc', 'transfer', 'ota'];

    /** Methods whose payments need a reference (transfer number, OTA booking) to match them later. */
    public const REFERENCED_PAYMENT_METHODS = ['transfer', 'ota'];

    /** How staff hand a guest's credit back at the property. */
    public const REFUND_METHODS = ['cash', 'edc', 'transfer'];

    /** Charge lines a discount may reduce (C4.2). */
    public const DISCOUNTABLE_TYPES = ['room_charge', 'addon'];

    /**
     * Money the guest paid or got back, as opposed to charges and their adjustments (discounts,
     * transfers, reversals of charges): payments and refunds, and reversals of those.
     */
    public static function isPaymentSide(string $entryType, ?string $reversedEntryType = null): bool
    {
        return in_array($entryType, self::PAYMENT_TYPES, true)
            || ($entryType === 'reversal' && in_array($reversedEntryType, self::PAYMENT_TYPES, true));
    }

    /**
     * Charges and payments of a set of entries, for totals shown to staff and guests.
     *
     * @param  iterable<FolioEntry>  $entries  all entries of the folio (reversed entries are looked up among them)
     * @return array{charges: int, payments: int}
     */
    public static function totals(iterable $entries): array
    {
        $types = [];
        foreach ($entries as $entry) {
            $types[$entry->id] = $entry->entry_type;
        }

        $charges = 0;
        $payments = 0;
        foreach ($entries as $entry) {
            $reversedType = $entry->reversed_entry_id !== null ? ($types[$entry->reversed_entry_id] ?? null) : null;
            if (self::isPaymentSide($entry->entry_type, $reversedType)) {
                $payments -= (int) $entry->amount_minor;
            } else {
                $charges += (int) $entry->amount_minor;
            }
        }

        return ['charges' => $charges, 'payments' => $payments];
    }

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
        'parent_entry_id',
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

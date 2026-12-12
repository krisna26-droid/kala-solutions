<?php

namespace App\Models;

use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentTransaction extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_PAID = 'paid';

    public const STATUS_AUTHORIZED = 'authorized';

    public const STATUS_CAPTURED = 'captured';

    public const STATUS_CANCELED = 'canceled';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_FAILED = 'failed';

    public const STATUS_PARTIALLY_REFUNDED = 'partially_refunded';

    public const STATUS_REFUNDED = 'refunded';

    /** Allowed status transitions; anything else is a bug or a replayed/out-of-order event. */
    private const TRANSITIONS = [
        self::STATUS_PENDING => [self::STATUS_PAID, self::STATUS_AUTHORIZED, self::STATUS_EXPIRED, self::STATUS_FAILED, self::STATUS_CANCELED],
        self::STATUS_AUTHORIZED => [self::STATUS_CAPTURED, self::STATUS_CANCELED, self::STATUS_EXPIRED],
        self::STATUS_PAID => [self::STATUS_PARTIALLY_REFUNDED, self::STATUS_REFUNDED],
        self::STATUS_CAPTURED => [self::STATUS_PARTIALLY_REFUNDED, self::STATUS_REFUNDED],
        self::STATUS_PARTIALLY_REFUNDED => [self::STATUS_PARTIALLY_REFUNDED, self::STATUS_REFUNDED],
        self::STATUS_CANCELED => [],
        self::STATUS_EXPIRED => [],
        self::STATUS_FAILED => [],
        self::STATUS_REFUNDED => [],
    ];

    /** Card hold authorizations lapse at the card network after this many days. */
    public const AUTHORIZATION_VALID_DAYS = 7;

    protected $fillable = [
        'tenant_id',
        'property_id',
        'folio_id',
        'provider',
        'external_reference',
        'provider_payment_id',
        'provider_session_id',
        'provider_payment_request_id',
        'amount_minor',
        'authorized_amount_minor',
        'captured_amount_minor',
        'refunded_amount_minor',
        'currency',
        'status',
        'capture_method',
        'purpose',
        'checkout_url',
        'expires_at',
        'paid_at',
        'authorized_at',
        'authorization_expires_at',
        'captured_at',
        'canceled_at',
        'metadata',
    ];

    protected $casts = [
        'amount_minor' => 'integer',
        'authorized_amount_minor' => 'integer',
        'captured_amount_minor' => 'integer',
        'refunded_amount_minor' => 'integer',
        'expires_at' => 'datetime',
        'paid_at' => 'datetime',
        'authorized_at' => 'datetime',
        'authorization_expires_at' => 'datetime',
        'captured_at' => 'datetime',
        'canceled_at' => 'datetime',
        'metadata' => 'array',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    public function canTransitionTo(string $status): bool
    {
        return in_array($status, self::TRANSITIONS[$this->status] ?? [], true);
    }

    public function assertCanTransitionTo(string $status): void
    {
        if (! $this->canTransitionTo($status)) {
            throw new DomainException("Payment {$this->external_reference} cannot move from [{$this->status}] to [{$status}].");
        }
    }

    public function isManualCapture(): bool
    {
        return $this->capture_method === 'manual';
    }

    /** A card hold whose funds are still blocked on the guest's card and can still be captured. */
    public function isLiveAuthorization(): bool
    {
        return $this->isManualCapture()
            && $this->status === self::STATUS_AUTHORIZED
            && ($this->authorization_expires_at === null || $this->authorization_expires_at->isFuture());
    }

    /** Amount actually collected from the guest (captured hold or paid invoice). */
    public function collectedAmountMinor(): int
    {
        return $this->isManualCapture() ? (int) $this->captured_amount_minor : (int) $this->amount_minor;
    }
}

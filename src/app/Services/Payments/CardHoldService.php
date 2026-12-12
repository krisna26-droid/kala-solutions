<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Services\Finance\FolioService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Card holds (pre-authorization with manual capture) and refunds through Xendit.
 *
 * - A hold never touches the folio: no money has moved yet.
 * - Capturing posts exactly the captured amount to the folio (idempotent per transaction).
 * - A refund is posted to the folio only once Xendit confirms it (refunds are asynchronous).
 * Every mutation locks the transaction row, so double clicks and concurrent webhooks
 * cannot capture, release or refund the same money twice.
 */
final class CardHoldService
{
    public const PURPOSES = ['deposit', 'guarantee', 'incidentals'];

    public function __construct(
        private readonly XenditGatewayAdapter $xendit,
        private readonly FolioService $folios,
    ) {}

    /** @param  array<string, mixed>  $customer */
    public function requestHold(Folio $folio, int $amountMinor, string $purpose = 'deposit', array $customer = [], ?int $actorId = null): PaymentTransaction
    {
        if ($amountMinor <= 0) {
            throw new DomainException('Hold amount must be greater than zero.');
        }

        if (! in_array($purpose, self::PURPOSES, true)) {
            throw new DomainException("Unknown hold purpose [{$purpose}].");
        }

        if ($folio->status === 'closed') {
            throw new DomainException('Cannot place a card hold on a closed folio.');
        }

        $property = Property::withoutGlobalScopes()->findOrFail($folio->property_id);

        $tx = PaymentTransaction::create([
            'tenant_id' => $folio->tenant_id,
            'property_id' => $folio->property_id,
            'folio_id' => $folio->id,
            'provider' => 'xendit',
            'external_reference' => strtoupper((string) $property->code) . '-HOLD-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(6)),
            'amount_minor' => $amountMinor,
            'currency' => strtoupper((string) ($folio->currency_code ?: 'IDR')),
            'status' => PaymentTransaction::STATUS_PENDING,
            'capture_method' => 'manual',
            'purpose' => $purpose,
            'metadata' => ['customer' => $customer, 'requested_by_user_id' => $actorId],
        ]);

        try {
            $session = $this->xendit->createHoldSession($tx, $customer);
        } catch (\Throwable $e) {
            $tx->forceFill(['status' => PaymentTransaction::STATUS_FAILED])->save();

            throw $e;
        }

        $tx->forceFill([
            'provider_session_id' => $session['session_id'],
            'checkout_url' => $session['checkout_url'],
            'expires_at' => $session['expires_at'],
        ])->save();

        $this->audit($tx, 'payment.hold.requested', $actorId, ['amount_minor' => $amountMinor, 'purpose' => $purpose]);

        return $tx->refresh();
    }

    /** Called when Xendit reports the card as authorized (payment_session.completed). Idempotent. */
    public function markAuthorized(PaymentTransaction $tx, string $paymentId, string $paymentRequestId, ?int $authorizedAmountMinor = null): PaymentTransaction
    {
        return DB::transaction(function () use ($tx, $paymentId, $paymentRequestId, $authorizedAmountMinor): PaymentTransaction {
            $locked = $this->lock($tx);

            if ($locked->status === PaymentTransaction::STATUS_AUTHORIZED && $locked->provider_payment_id === $paymentId) {
                return $locked;
            }

            if (! $locked->isManualCapture()) {
                throw new DomainException('Only manual-capture transactions can be authorized.');
            }

            $locked->assertCanTransitionTo(PaymentTransaction::STATUS_AUTHORIZED);

            $amount = $authorizedAmountMinor ?? (int) $locked->amount_minor;
            if ($amount <= 0 || $amount > (int) $locked->amount_minor) {
                throw new DomainException('Authorized amount does not match the requested hold.');
            }

            $locked->forceFill([
                'status' => PaymentTransaction::STATUS_AUTHORIZED,
                'provider_payment_id' => $paymentId,
                'provider_payment_request_id' => $paymentRequestId,
                'authorized_amount_minor' => $amount,
                'authorized_at' => now(),
                'authorization_expires_at' => now()->addDays(PaymentTransaction::AUTHORIZATION_VALID_DAYS),
            ])->save();

            $this->audit($locked, 'payment.hold.authorized', null, ['amount_minor' => $amount, 'payment_id' => $paymentId]);

            return $locked;
        });
    }

    /** Captures part or all of an authorized hold and posts the captured amount to the folio. */
    public function capture(PaymentTransaction $tx, int $amountMinor, int $actorId): PaymentTransaction
    {
        return DB::transaction(function () use ($tx, $amountMinor, $actorId): PaymentTransaction {
            $locked = $this->lock($tx);

            $locked->assertCanTransitionTo(PaymentTransaction::STATUS_CAPTURED);

            if ($amountMinor <= 0 || $amountMinor > (int) $locked->authorized_amount_minor) {
                throw new DomainException('Capture amount must be between 1 and the authorized amount.');
            }

            if ($locked->authorization_expires_at !== null && $locked->authorization_expires_at->isPast()) {
                throw new DomainException('This card hold has expired and can no longer be captured.');
            }

            $result = $this->xendit->captureAuthorization($locked, $amountMinor);

            $locked->forceFill([
                'status' => PaymentTransaction::STATUS_CAPTURED,
                'captured_amount_minor' => $amountMinor,
                'captured_at' => now(),
                'paid_at' => $locked->paid_at ?? now(),
            ])->save();

            if ($locked->folio_id !== null) {
                $folio = $this->folioOf($locked);
                $this->folios->recordOnlinePayment(
                    $folio,
                    $locked->provider,
                    $locked->external_reference,
                    $amountMinor,
                    $this->businessDate($locked),
                    $locked->id,
                );
            }

            $this->audit($locked, 'payment.hold.captured', $actorId, [
                'amount_minor' => $amountMinor,
                'authorized_amount_minor' => (int) $locked->authorized_amount_minor,
                'provider_status' => $result['status'],
            ]);

            return $locked;
        });
    }

    /**
     * Records a capture reported by Xendit (payment.capture) that our own API call did not record,
     * e.g. after a timeout or a capture done in the Xendit dashboard. Idempotent.
     */
    public function recordCaptureFromProvider(PaymentTransaction $tx, int $amountMinor): PaymentTransaction
    {
        return DB::transaction(function () use ($tx, $amountMinor): PaymentTransaction {
            $locked = $this->lock($tx);

            if ($locked->status !== PaymentTransaction::STATUS_AUTHORIZED) {
                return $locked;
            }

            if ($amountMinor <= 0 || $amountMinor > (int) $locked->authorized_amount_minor) {
                throw new DomainException('Captured amount reported by Xendit does not fit the authorization.');
            }

            $locked->forceFill([
                'status' => PaymentTransaction::STATUS_CAPTURED,
                'captured_amount_minor' => $amountMinor,
                'captured_at' => now(),
                'paid_at' => $locked->paid_at ?? now(),
            ])->save();

            if ($locked->folio_id !== null) {
                $this->folios->recordOnlinePayment(
                    $this->folioOf($locked),
                    $locked->provider,
                    $locked->external_reference,
                    $amountMinor,
                    $this->businessDate($locked),
                    $locked->id,
                );
            }

            $this->audit($locked, 'payment.hold.captured', null, ['amount_minor' => $amountMinor, 'source' => 'provider_webhook']);

            return $locked;
        });
    }

    /** Pending session or authorization lapsed at Xendit. Idempotent; ignores settled states. */
    public function markExpired(PaymentTransaction $tx): PaymentTransaction
    {
        return $this->markTerminal($tx, PaymentTransaction::STATUS_EXPIRED, 'payment.hold.expired');
    }

    /** Payment collection failed before any money moved. Idempotent; ignores settled states. */
    public function markFailed(PaymentTransaction $tx): PaymentTransaction
    {
        return $this->markTerminal($tx, PaymentTransaction::STATUS_FAILED, 'payment.hold.failed');
    }

    /**
     * A refund created outside Kala (Xendit dashboard). Recorded and posted like our own refunds.
     * Returns null when it cannot be reconciled automatically (flagged for review instead).
     */
    public function registerExternalRefund(PaymentTransaction $tx, string $providerRefundId, int $amountMinor, ?string $providerReference = null): ?PaymentRefund
    {
        $refund = DB::transaction(function () use ($tx, $providerRefundId, $amountMinor, $providerReference): ?PaymentRefund {
            $locked = $this->lock($tx);

            $existing = PaymentRefund::query()->where('provider_refund_id', $providerRefundId)->first();
            if ($existing !== null) {
                return $existing;
            }

            $reserved = (int) PaymentRefund::query()
                ->where('payment_transaction_id', $locked->id)
                ->whereIn('status', [PaymentRefund::STATUS_PENDING, PaymentRefund::STATUS_SUCCEEDED])
                ->sum('amount_minor');
            $refundable = $locked->collectedAmountMinor() - $reserved;

            $refundableState = in_array($locked->status, [
                PaymentTransaction::STATUS_PAID,
                PaymentTransaction::STATUS_CAPTURED,
                PaymentTransaction::STATUS_PARTIALLY_REFUNDED,
            ], true);

            if (! $refundableState || $amountMinor <= 0 || $amountMinor > $refundable) {
                $meta = $locked->metadata ?? [];
                $meta['needs_review'] = [
                    'reason' => 'external_refund_not_reconcilable',
                    'provider_refund_id' => $providerRefundId,
                    'amount_minor' => $amountMinor,
                    'refundable_minor' => max(0, $refundable),
                    'at' => now()->toIso8601String(),
                ];
                $locked->forceFill(['metadata' => $meta])->save();
                $this->audit($locked, 'payment.refund.needs_review', null, $meta['needs_review']);

                return null;
            }

            $refund = PaymentRefund::create([
                'tenant_id' => $locked->tenant_id,
                'property_id' => $locked->property_id,
                'payment_transaction_id' => $locked->id,
                'provider' => $locked->provider,
                'reference_id' => Str::limit($providerReference ?: 'EXT-' . $providerRefundId, 64, ''),
                'provider_refund_id' => $providerRefundId,
                'amount_minor' => $amountMinor,
                'currency' => $locked->currency,
                'reason' => 'Refund created in the Xendit dashboard',
                'status' => PaymentRefund::STATUS_PENDING,
            ]);
            $this->audit($locked, 'payment.refund.requested', null, ['refund_id' => $refund->id, 'amount_minor' => $amountMinor, 'source' => 'provider_webhook']);

            return $refund;
        });

        return $refund === null ? null : $this->markRefundSucceeded($refund, $providerRefundId);
    }

    private function markTerminal(PaymentTransaction $tx, string $status, string $action): PaymentTransaction
    {
        return DB::transaction(function () use ($tx, $status, $action): PaymentTransaction {
            $locked = $this->lock($tx);

            if (! in_array($locked->status, [PaymentTransaction::STATUS_PENDING, PaymentTransaction::STATUS_AUTHORIZED], true)
                || ! $locked->canTransitionTo($status)) {
                return $locked;
            }

            $previous = $locked->status;
            $locked->forceFill(['status' => $status])->save();
            $this->audit($locked, $action, null, ['previous_status' => $previous]);

            return $locked;
        });
    }

    /** Voids an authorized hold; the held funds are released to the guest. */
    public function release(PaymentTransaction $tx, int $actorId): PaymentTransaction
    {
        return DB::transaction(function () use ($tx, $actorId): PaymentTransaction {
            $locked = $this->lock($tx);

            if ($locked->status !== PaymentTransaction::STATUS_AUTHORIZED) {
                throw new DomainException('Only an authorized card hold can be released.');
            }

            $this->xendit->cancelAuthorization($locked);

            $locked->forceFill([
                'status' => PaymentTransaction::STATUS_CANCELED,
                'canceled_at' => now(),
            ])->save();

            $this->audit($locked, 'payment.hold.released', $actorId, ['amount_minor' => (int) $locked->authorized_amount_minor]);

            return $locked;
        });
    }

    /** Requests a (partial) refund of collected money. Pending refunds reserve their amount. */
    public function refund(PaymentTransaction $tx, int $amountMinor, string $reason, int $actorId): PaymentRefund
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw new DomainException('A refund reason is required.');
        }

        [$refund, $providerStatus] = DB::transaction(function () use ($tx, $amountMinor, $reason, $actorId): array {
            $locked = $this->lock($tx);

            if (! in_array($locked->status, [
                PaymentTransaction::STATUS_PAID,
                PaymentTransaction::STATUS_CAPTURED,
                PaymentTransaction::STATUS_PARTIALLY_REFUNDED,
            ], true)) {
                throw new DomainException('Only collected payments can be refunded.');
            }

            $reserved = (int) PaymentRefund::query()
                ->where('payment_transaction_id', $locked->id)
                ->whereIn('status', [PaymentRefund::STATUS_PENDING, PaymentRefund::STATUS_SUCCEEDED])
                ->sum('amount_minor');
            $refundable = $locked->collectedAmountMinor() - $reserved;

            if ($amountMinor <= 0 || $amountMinor > $refundable) {
                throw new DomainException("Refund amount must be between 1 and {$refundable}.");
            }

            $refund = PaymentRefund::create([
                'tenant_id' => $locked->tenant_id,
                'property_id' => $locked->property_id,
                'payment_transaction_id' => $locked->id,
                'provider' => $locked->provider,
                'reference_id' => 'RFD-' . $locked->id . '-' . Str::upper(Str::random(10)),
                'amount_minor' => $amountMinor,
                'currency' => $locked->currency,
                'reason' => Str::limit($reason, 250, ''),
                'status' => PaymentRefund::STATUS_PENDING,
                'requested_by_user_id' => $actorId,
            ]);

            $result = $this->xendit->createRefund($locked, $refund);

            $refund->forceFill(['provider_refund_id' => $result['provider_refund_id']])->save();
            $this->audit($locked, 'payment.refund.requested', $actorId, [
                'refund_id' => $refund->id,
                'amount_minor' => $amountMinor,
                'reason' => $refund->reason,
            ]);

            return [$refund, $result['status']];
        });

        // Some channels refund instantly; otherwise the refund webhook completes it.
        return match ($providerStatus) {
            'SUCCEEDED' => $this->markRefundSucceeded($refund),
            'FAILED' => $this->markRefundFailed($refund, 'PROVIDER_REJECTED'),
            default => $refund->refresh(),
        };
    }

    /** Idempotent: posts the refund to the folio exactly once. */
    public function markRefundSucceeded(PaymentRefund $refund, ?string $providerRefundId = null): PaymentRefund
    {
        return DB::transaction(function () use ($refund, $providerRefundId): PaymentRefund {
            /** @var PaymentRefund $lockedRefund */
            $lockedRefund = PaymentRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($lockedRefund->status === PaymentRefund::STATUS_SUCCEEDED) {
                return $lockedRefund;
            }

            if ($lockedRefund->status !== PaymentRefund::STATUS_PENDING) {
                throw new DomainException("Refund {$lockedRefund->reference_id} is {$lockedRefund->status} and cannot succeed.");
            }

            $tx = $this->lock($lockedRefund->transaction()->firstOrFail());
            $refundedTotal = (int) $tx->refunded_amount_minor + (int) $lockedRefund->amount_minor;
            $newStatus = $refundedTotal >= $tx->collectedAmountMinor()
                ? PaymentTransaction::STATUS_REFUNDED
                : PaymentTransaction::STATUS_PARTIALLY_REFUNDED;
            $tx->assertCanTransitionTo($newStatus);

            $entryId = null;
            if ($tx->folio_id !== null) {
                $entryId = $this->folios->recordOnlineRefund(
                    $this->folioOf($tx),
                    $tx->provider,
                    $lockedRefund->reference_id,
                    (int) $lockedRefund->amount_minor,
                    $this->businessDate($tx),
                    $lockedRefund->id,
                    $lockedRefund->requested_by_user_id,
                )->id;
            }

            $tx->forceFill(['refunded_amount_minor' => $refundedTotal, 'status' => $newStatus])->save();
            $lockedRefund->forceFill([
                'status' => PaymentRefund::STATUS_SUCCEEDED,
                'provider_refund_id' => $providerRefundId ?? $lockedRefund->provider_refund_id,
                'folio_entry_id' => $entryId,
                'succeeded_at' => now(),
            ])->save();

            $this->audit($tx, 'payment.refund.succeeded', null, ['refund_id' => $lockedRefund->id, 'amount_minor' => (int) $lockedRefund->amount_minor]);

            return $lockedRefund;
        });
    }

    public function markRefundFailed(PaymentRefund $refund, string $failureCode): PaymentRefund
    {
        return DB::transaction(function () use ($refund, $failureCode): PaymentRefund {
            /** @var PaymentRefund $lockedRefund */
            $lockedRefund = PaymentRefund::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();

            if ($lockedRefund->status !== PaymentRefund::STATUS_PENDING) {
                return $lockedRefund;
            }

            $lockedRefund->forceFill(['status' => PaymentRefund::STATUS_FAILED, 'failure_code' => Str::limit($failureCode, 100, '')])->save();

            $tx = $lockedRefund->transaction()->firstOrFail();
            $this->audit($tx, 'payment.refund.failed', null, ['refund_id' => $lockedRefund->id, 'failure_code' => $failureCode]);

            return $lockedRefund;
        });
    }

    private function lock(PaymentTransaction $tx): PaymentTransaction
    {
        return PaymentTransaction::query()->whereKey($tx->id)->lockForUpdate()->firstOrFail();
    }

    private function folioOf(PaymentTransaction $tx): Folio
    {
        $folio = Folio::withoutGlobalScopes()->findOrFail($tx->folio_id);

        if ((int) $folio->property_id !== (int) $tx->property_id || (int) $folio->tenant_id !== (int) $tx->tenant_id) {
            throw new DomainException('Folio does not belong to the payment property.');
        }

        return $folio;
    }

    private function businessDate(PaymentTransaction $tx): string
    {
        $property = Property::withoutGlobalScopes()->find($tx->property_id);

        return $property?->current_business_date?->toDateString() ?? now()->toDateString();
    }

    /** @param  array<string, mixed>  $metadata */
    private function audit(PaymentTransaction $tx, string $action, ?int $actorId, array $metadata): void
    {
        AuditLog::withoutGlobalScopes()->create([
            'tenant_id' => $tx->tenant_id,
            'actor_id' => $actorId,
            'action' => $action,
            'auditable_type' => PaymentTransaction::class,
            'auditable_id' => $tx->id,
            'metadata' => $metadata + ['external_reference' => $tx->external_reference],
        ]);
    }
}

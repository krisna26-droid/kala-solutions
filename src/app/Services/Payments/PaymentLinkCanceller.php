<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\PaymentTransaction;
use App\Models\Reservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Closes the payment links still open on a stay once it ends (check-out, cancellation, no-show),
 * so a guest cannot pay a folio that is already settled. Card holds are not links: they follow
 * their own capture and release flow and are left alone here.
 */
class PaymentLinkCanceller
{
    public function __construct(private readonly PaymentGatewayService $gateways) {}

    /**
     * @return array{canceled: list<string>, failed: list<string>} external references
     */
    public function cancelPendingForReservation(Reservation $reservation, string $reason, ?int $actorId = null): array
    {
        $result = ['canceled' => [], 'failed' => []];

        foreach ($this->pendingLinksQuery($reservation)->orderBy('id')->pluck('id') as $id) {
            $outcome = $this->cancelOne((int) $id, $reason, $actorId);
            if ($outcome['status'] === 'canceled') {
                $result['canceled'][] = $outcome['reference'];
            } elseif ($outcome['status'] === 'failed') {
                $result['failed'][] = $outcome['reference'];
            }
        }

        return $result;
    }

    /**
     * Cancels one payment link if it is still open. "skipped" means it was paid, expired or
     * cancelled meanwhile; "failed" means the gateway would not close it (it stays pending).
     *
     * @return array{status: 'canceled'|'skipped'|'failed', reference: string, error?: string}
     */
    public function cancelOne(int $transactionId, string $reason, ?int $actorId = null): array
    {
        try {
            $reference = DB::transaction(function () use ($transactionId, $reason, $actorId): ?string {
                // Lock the row: a webhook settling the same link waits, then sees it canceled or paid.
                $tx = PaymentTransaction::withoutGlobalScopes()->whereKey($transactionId)->lockForUpdate()->first();
                if ($tx === null || $tx->status !== PaymentTransaction::STATUS_PENDING) {
                    return null;
                }

                $this->gateways->adapter($tx->provider)->expirePaymentLink($tx);

                $tx->assertCanTransitionTo(PaymentTransaction::STATUS_CANCELED);
                $tx->update([
                    'status' => PaymentTransaction::STATUS_CANCELED,
                    'metadata' => array_merge($tx->metadata ?? [], [
                        'canceled_reason' => $reason,
                        'canceled_at' => now()->toIso8601String(),
                    ]),
                ]);
                $this->audit($tx, 'payment.link_canceled', $actorId, ['reason' => $reason]);

                return $tx->external_reference;
            });
        } catch (\Throwable $e) {
            $tx = PaymentTransaction::withoutGlobalScopes()->find($transactionId);
            $reference = (string) ($tx?->external_reference ?? '');
            if ($tx !== null) {
                Log::warning('Payment link could not be cancelled at the gateway.', [
                    'transaction_id' => $tx->id,
                    'provider' => $tx->provider,
                    'error' => $e->getMessage(),
                ]);
                $this->audit($tx, 'payment.link_cancel_failed', $actorId, ['reason' => $reason, 'error' => mb_substr($e->getMessage(), 0, 250)]);
            }

            return ['status' => 'failed', 'reference' => $reference, 'error' => $e->getMessage()];
        }

        if ($reference === null) {
            return ['status' => 'skipped', 'reference' => (string) (PaymentTransaction::withoutGlobalScopes()->find($transactionId)?->external_reference ?? '')];
        }

        return ['status' => 'canceled', 'reference' => $reference];
    }

    /** A payment link (not a card hold) that the guest can still pay. */
    public static function isOpenLink(PaymentTransaction $tx): bool
    {
        return $tx->status === PaymentTransaction::STATUS_PENDING && $tx->capture_method !== 'manual';
    }

    /** Staff-facing note for links the gateway would not close; empty when there are none. */
    public static function openLinksWarning(array $references): string
    {
        if ($references === []) {
            return '';
        }

        return ' ' . __('flash.open_links_warning', ['refs' => implode(', ', $references)]);
    }

    /** @return list<string> external references of links the guest can still pay */
    public function pendingReferences(Reservation $reservation): array
    {
        return $this->pendingLinksQuery($reservation)->orderBy('id')->pluck('external_reference')->all();
    }

    /** The most recent payment link of the stay the guest can still pay, if any. */
    public function latestOpenLink(Reservation $reservation): ?PaymentTransaction
    {
        return $this->pendingLinksQuery($reservation)->whereNotNull('checkout_url')->latest('id')->first();
    }

    /** @return Builder<PaymentTransaction> */
    private function pendingLinksQuery(Reservation $reservation): Builder
    {
        $folioIds = Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->pluck('id');

        return PaymentTransaction::withoutGlobalScopes()
            ->whereIn('folio_id', $folioIds)
            ->where('status', PaymentTransaction::STATUS_PENDING)
            ->where(fn (Builder $q) => $q->whereNull('capture_method')->orWhere('capture_method', '!=', 'manual'));
    }

    private function audit(PaymentTransaction $tx, string $action, ?int $actorId, array $metadata): void
    {
        AuditLog::create([
            'tenant_id' => $tx->tenant_id,
            'actor_id' => $actorId,
            'action' => $action,
            'auditable_type' => PaymentTransaction::class,
            'auditable_id' => $tx->id,
            'metadata' => ['external_reference' => $tx->external_reference, 'provider' => $tx->provider] + $metadata,
        ]);
    }
}

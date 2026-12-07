<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\PaymentRefund;
use App\Models\PaymentTransaction;
use App\Models\PaymentWebhookEvent;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Xendit Payments API v3 / Payment Sessions webhooks: {event, business_id, created, data}.
 *
 * - The callback token is checked against the property that owns the payment (or the property
 *   in the URL when the payment is unknown); unknown payments are acknowledged, not retried.
 * - Each event id is processed once; every state change is idempotent and ignores events that
 *   arrive out of order, so Xendit retries can never move money twice.
 */
final class XenditPaymentsWebhookHandler
{
    public function __construct(
        private readonly XenditGatewayAdapter $adapter,
        private readonly CardHoldService $holds,
    ) {}

    public static function looksLikeV3(array $payload): bool
    {
        return is_string($payload['event'] ?? null) && is_array($payload['data'] ?? null);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handle(string $eventId, string $rawPayload, array $headers, array $payload, ?string $propertyCode): array
    {
        $event = (string) $payload['event'];
        $data = (array) $payload['data'];

        $scopedProperty = null;
        if ($propertyCode !== null && $propertyCode !== '') {
            $scopedProperty = Property::findByPublicCode($propertyCode);
            if ($scopedProperty === null) {
                throw new DomainException('Invalid webhook signature.');
            }
        }

        $refund = str_starts_with($event, 'refund.') ? $this->findRefund($data, $scopedProperty) : null;
        $tx = $refund?->transaction()->first() ?? $this->findTransaction($event, $data, $scopedProperty);

        $tokenPropertyId = $tx?->property_id ?? $scopedProperty?->id;
        if (! $this->adapter->verifyWebhookSignatureWithSecret($rawPayload, $headers, $this->webhookToken($tokenPropertyId))) {
            throw new DomainException('Invalid webhook signature.');
        }

        return DB::transaction(function () use ($eventId, $rawPayload, $event, $data, $tx, $refund): array {
            $alreadyProcessed = PaymentWebhookEvent::query()
                ->where('provider', 'xendit')
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->exists();

            if ($alreadyProcessed) {
                return ['idempotent_skip' => true, 'status' => 'already_processed'];
            }

            $outcome = $tx === null
                ? 'ignored'
                : $this->apply($event, $data, $tx, $refund);

            PaymentWebhookEvent::create([
                'provider' => 'xendit',
                'event_id' => $eventId,
                'payload_hash' => hash('sha256', $rawPayload),
                'status' => $outcome === 'ignored' ? 'ignored' : 'processed',
                'processed_at' => now(),
            ]);

            if ($outcome === 'ignored') {
                Log::info('Xendit v3 webhook ignored.', ['event' => $event, 'transaction_id' => $tx?->id]);
            }

            return [
                'idempotent_skip' => false,
                'event' => $event,
                'transaction_id' => $tx?->id,
                'status' => $outcome,
            ];
        });
    }

    /** @param  array<string, mixed>  $data */
    private function apply(string $event, array $data, PaymentTransaction $tx, ?PaymentRefund $refund): string
    {
        switch ($event) {
            case 'payment_session.completed':
            case 'payment.authorization':
                if (! $tx->isManualCapture() || $tx->status !== PaymentTransaction::STATUS_PENDING) {
                    return $tx->status === PaymentTransaction::STATUS_AUTHORIZED ? $tx->status : 'ignored';
                }
                if (blank($data['payment_id'] ?? null) || blank($data['payment_request_id'] ?? null)) {
                    throw new DomainException('Authorization webhook is missing payment identifiers.');
                }
                $amount = isset($data['amount']) ? (int) $data['amount'] : (isset($data['request_amount']) ? (int) $data['request_amount'] : null);

                return $this->holds->markAuthorized($tx, (string) $data['payment_id'], (string) $data['payment_request_id'], $amount)->status;

            case 'payment_session.expired':
            case 'payment.expiry':
                return $this->holds->markExpired($tx)->status;

            case 'payment.failure':
                return $this->holds->markFailed($tx)->status;

            case 'payment.capture':
                if (strtoupper((string) ($data['status'] ?? 'SUCCEEDED')) !== 'SUCCEEDED') {
                    return 'ignored';
                }
                if ($tx->status !== PaymentTransaction::STATUS_AUTHORIZED) {
                    return $tx->status;
                }
                $captured = $this->capturedAmount($data);
                if ($captured <= 0) {
                    throw new DomainException('Capture webhook does not report a captured amount.');
                }

                return $this->holds->recordCaptureFromProvider($tx, $captured)->status;

            case 'refund.succeeded':
                if ($refund !== null) {
                    return $this->holds->markRefundSucceeded($refund, $this->refundId($data))->status;
                }
                $refundId = $this->refundId($data);
                if ($refundId === null) {
                    throw new DomainException('Refund webhook is missing the refund id.');
                }
                $external = $this->holds->registerExternalRefund($tx, $refundId, (int) ($data['amount'] ?? 0), $data['reference_id'] ?? null);

                return $external?->status ?? 'needs_review';

            case 'refund.failed':
                if ($refund === null) {
                    return 'ignored';
                }

                return $this->holds->markRefundFailed($refund, (string) ($data['failure_code'] ?? 'FAILED'))->status;

            default:
                return 'ignored';
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function findTransaction(string $event, array $data, ?Property $scopedProperty): ?PaymentTransaction
    {
        $lookups = [];
        if (str_starts_with($event, 'payment_session.')) {
            $lookups[] = ['provider_session_id', $data['payment_session_id'] ?? null];
        }
        $lookups[] = ['provider_payment_id', $data['payment_id'] ?? null];
        $lookups[] = ['provider_payment_request_id', $data['payment_request_id'] ?? null];
        if (! str_starts_with($event, 'refund.')) {
            $lookups[] = ['external_reference', $data['reference_id'] ?? null];
        }

        foreach ($lookups as [$column, $value]) {
            if (! is_string($value) || $value === '') {
                continue;
            }

            $query = PaymentTransaction::query()->where('provider', 'xendit')->where($column, $value);
            if ($scopedProperty !== null) {
                $query->where('property_id', $scopedProperty->id);
            }

            if ($tx = $query->first()) {
                return $tx;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $data */
    private function findRefund(array $data, ?Property $scopedProperty): ?PaymentRefund
    {
        foreach ([['provider_refund_id', $this->refundId($data)], ['reference_id', $data['reference_id'] ?? null]] as [$column, $value]) {
            if (! is_string($value) || $value === '') {
                continue;
            }

            $query = PaymentRefund::query()->where('provider', 'xendit')->where($column, $value);
            if ($scopedProperty !== null) {
                $query->where('property_id', $scopedProperty->id);
            }

            if ($refund = $query->first()) {
                return $refund;
            }
        }

        return null;
    }

    /** @param  array<string, mixed>  $data */
    private function refundId(array $data): ?string
    {
        $id = $data['refund_id'] ?? $data['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /** @param  array<string, mixed>  $data */
    private function capturedAmount(array $data): int
    {
        $captures = $data['captures'] ?? null;
        if (is_array($captures) && $captures !== []) {
            return (int) array_sum(array_map(static fn ($c) => (int) (is_array($c) ? ($c['capture_amount'] ?? 0) : 0), $captures));
        }

        return (int) ($data['captured_amount'] ?? 0);
    }

    private function webhookToken(?int $propertyId): ?string
    {
        if ($propertyId === null) {
            return null;
        }

        $gateway = PropertyPaymentGateway::withoutGlobalScopes()
            ->where('property_id', $propertyId)
            ->where('provider', 'xendit')
            ->where('is_active', true)
            ->first();

        return $gateway?->webhook_token_encrypted;
    }
}

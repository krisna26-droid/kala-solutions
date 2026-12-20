<?php

namespace App\Services\Payments;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\PaymentTransaction;
use App\Models\PaymentWebhookEvent;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Services\Finance\FolioService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class PaymentGatewayService
{
    /**
     * @var array<string, PaymentGatewayInterface>
     */
    private array $adapters;

    public function __construct(
        XenditGatewayAdapter $xendit,
        FlywireGatewayAdapter $flywire,
        private readonly ?FolioService $folioService = null,
    ) {
        $this->adapters = [
            'xendit' => $xendit,
            'flywire' => $flywire,
        ];
    }

    public function adapter(string $provider): PaymentGatewayInterface
    {
        $key = strtolower($provider);
        if (! isset($this->adapters[$key])) {
            throw new DomainException("Unsupported payment provider: {$provider}");
        }

        return $this->adapters[$key];
    }

    /**
     * Create a payment link (Xendit / Flywire) and persist a pending transaction.
     *
     * @param  array<string, mixed>  $customer
     */
    public function createInvoice(
        Property $property,
        string $provider,
        int $amountMinor,
        string $currency = 'IDR',
        ?int $folioId = null,
        array $customer = []
    ): PaymentTransaction {
        if ($amountMinor <= 0) {
            throw new DomainException('Payment amount must be greater than zero.');
        }

        $adapter = $this->adapter($provider);

        if ($folioId !== null) {
            $folioBelongsToProperty = Folio::withoutGlobalScopes()
                ->whereKey($folioId)
                ->where('tenant_id', $property->tenant_id)
                ->where('property_id', $property->id)
                ->exists();

            if (! $folioBelongsToProperty) {
                throw new DomainException('Folio does not belong to this property.');
            }

            // A link on a closed folio would let the guest pay a stay that is already settled.
            $closed = Folio::withoutGlobalScopes()->whereKey($folioId)->where('status', 'closed')->value('folio_number');
            if ($closed !== null) {
                throw new DomainException("Folio {$closed} sudah ditutup saat check-out; link pembayaran baru tidak bisa dibuat.");
            }
        }

        $externalRef = strtoupper($property->code) . '-' . now()->format('YmdHis') . '-' . Str::upper(Str::random(6));

        $tx = PaymentTransaction::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'folio_id' => $folioId,
            'provider' => $adapter->provider(),
            'external_reference' => $externalRef,
            'amount_minor' => $amountMinor,
            'currency' => strtoupper($currency),
            'status' => 'pending',
            'metadata' => [
                'customer' => $customer,
            ],
        ]);

        $link = $adapter->createPaymentLink($tx, $customer);

        $tx->update([
            'provider_payment_id' => $link['provider_payment_id'],
            'checkout_url' => $link['checkout_url'],
            'expires_at' => $link['expires_at'],
        ]);

        return $tx->refresh();
    }

    /**
     * Process an incoming payment webhook with strict per-property signature verification,
     * idempotency, and automatic posting to the linked Folio ledger.
     *
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function handleWebhook(
        string $provider,
        string $eventId,
        string $rawPayload,
        array $headers,
        array $payload,
        ?string $propertyCode = null
    ): array {
        $adapter = $this->adapter($provider);

        // Payments API v3 / Payment Sessions events ({event, data}) have their own handler;
        // the branch below keeps serving the legacy invoice callbacks.
        if ($adapter->provider() === 'xendit' && XenditPaymentsWebhookHandler::looksLikeV3($payload)) {
            return app(XenditPaymentsWebhookHandler::class)->handle($eventId, $rawPayload, $headers, $payload, $propertyCode);
        }

        $externalRef = (string) ($payload['external_reference'] ?? $payload['external_id'] ?? '');

        $scopedProperty = null;
        $overrideToken = null;

        if ($propertyCode !== null && $propertyCode !== '') {
            $scopedProperty = Property::findByPublicCode($propertyCode);

            if (! $scopedProperty) {
                throw new DomainException('Invalid webhook signature.');
            }

            $gateway = PropertyPaymentGateway::withoutGlobalScopes()
                ->where('property_id', $scopedProperty->id)
                ->where('provider', $adapter->provider())
                ->where('is_active', true)
                ->first();

            $overrideToken = $gateway?->webhook_token_encrypted;
        } elseif ($externalRef !== '') {
            $candidate = PaymentTransaction::withoutGlobalScopes()
                ->where('provider', $adapter->provider())
                ->where('external_reference', $externalRef)
                ->first(['property_id']);

            if ($candidate) {
                $gateway = PropertyPaymentGateway::withoutGlobalScopes()
                    ->where('property_id', $candidate->property_id)
                    ->where('provider', $adapter->provider())
                    ->where('is_active', true)
                    ->first();

                $overrideToken = $gateway?->webhook_token_encrypted;
            }
        }

        $isValidSignature = method_exists($adapter, 'verifyWebhookSignatureWithSecret')
            ? $adapter->verifyWebhookSignatureWithSecret($rawPayload, $headers, $overrideToken)
            : $adapter->verifyWebhookSignature($rawPayload, $headers);

        if (! $isValidSignature) {
            throw new DomainException('Invalid webhook signature.');
        }

        return $this->applyEvent($adapter, $eventId, $rawPayload, $payload, $externalRef, $scopedProperty);
    }

    /**
     * Local demos and QA (PAYMENTS_LOCAL_CHECKOUT, never production): settles a transaction made
     * by the local checkout exactly as a verified gateway webhook would, without a signature.
     *
     * @return array<string, mixed>
     */
    public function simulateStatus(PaymentTransaction $transaction, string $status): array
    {
        if (! LocalCheckout::owns($transaction)) {
            throw new DomainException('Only payment links made by the local checkout can be simulated.');
        }
        if (! in_array($status, ['paid', 'expired'], true)) {
            throw new DomainException("Unsupported simulated status: {$status}");
        }
        // A link that is already paid, expired or canceled stays as it is.
        if ($transaction->status !== 'pending') {
            return ['idempotent_skip' => true, 'status' => $transaction->status];
        }

        $payload = [
            'external_id' => $transaction->external_reference,
            'status' => strtoupper($status),
            'paid_amount' => (int) $transaction->amount_minor,
            'simulated' => true,
        ];
        $rawPayload = (string) json_encode($payload);
        $property = Property::withoutGlobalScopes()->find($transaction->property_id);

        return $this->applyEvent(
            $this->adapter($transaction->provider),
            'simulated-' . Str::uuid(),
            $rawPayload,
            $payload,
            $transaction->external_reference,
            $property,
        );
    }

    /**
     * Applies a verified payment event: idempotent per event id, updates the transaction and
     * posts a payment to its folio.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function applyEvent(PaymentGatewayInterface $adapter, string $eventId, string $rawPayload, array $payload, string $externalRef, ?Property $scopedProperty): array
    {
        return DB::transaction(function () use ($adapter, $eventId, $rawPayload, $payload, $externalRef, $scopedProperty) {
            $alreadyProcessed = PaymentWebhookEvent::query()
                ->where('provider', $adapter->provider())
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->exists();

            if ($alreadyProcessed) {
                return [
                    'idempotent_skip' => true,
                    'status' => 'already_processed',
                ];
            }

            $txQuery = PaymentTransaction::withoutGlobalScopes()
                ->where('provider', $adapter->provider())
                ->where('external_reference', $externalRef);

            if ($scopedProperty) {
                $txQuery->where('property_id', $scopedProperty->id);
            }

            $tx = $txQuery->lockForUpdate()->first();

            if (! $tx) {
                throw new DomainException("Payment transaction not found for reference: {$externalRef}");
            }

            $rawStatus = strtolower((string) ($payload['status'] ?? 'paid'));
            $newStatus = $rawStatus === 'settled' ? 'paid' : $rawStatus;

            if (! in_array($newStatus, ['paid', 'expired', 'failed', 'refunded'], true)) {
                throw new DomainException("Unsupported webhook status: {$newStatus}");
            }

            // A link canceled when the stay ended can still be paid if the guest had the page open
            // (or the gateway could not close it). The money is real: record it, and flag it.
            $wasClosed = in_array($tx->status, [PaymentTransaction::STATUS_CANCELED, PaymentTransaction::STATUS_EXPIRED], true);
            $previousStatus = $tx->status;

            $updates = ['status' => $newStatus];
            if ($newStatus === 'paid' && ! $tx->paid_at) {
                $updates['paid_at'] = now();
            }

            $meta = $tx->metadata ?? [];
            $meta['last_webhook_event_id'] = $eventId;
            $folioEntryId = null;

            if ($newStatus === 'paid' && $tx->folio_id) {
                $meta['folio_settlement_ready'] = true;

                $folio = Folio::withoutGlobalScopes()->find($tx->folio_id);

                // Defense in depth: jangan pernah memposting pembayaran ke folio di luar
                // properti pemilik transaksi (data lama atau link yang dibuat sebelum validasi).
                if ($folio && ((int) $folio->property_id !== (int) $tx->property_id
                    || (int) $folio->tenant_id !== (int) $tx->tenant_id)) {
                    Log::warning('Payment webhook blocked folio posting: folio/property mismatch.', [
                        'transaction_id' => $tx->id,
                        'transaction_property_id' => $tx->property_id,
                        'folio_id' => $folio->id,
                        'folio_property_id' => $folio->property_id,
                    ]);
                    $meta['folio_settlement_ready'] = false;
                    $meta['folio_settlement_blocked'] = 'property_mismatch';
                    $folio = null;
                }

                if ($folio) {
                    $property = Property::withoutGlobalScopes()->find($folio->property_id);
                    $businessDate = $property?->current_business_date?->toDateString() ?? now()->toDateString();
                    $folioSvc = $this->folioService ?? app(FolioService::class);

                    $entry = $folioSvc->recordOnlinePayment(
                        folio: $folio,
                        provider: $tx->provider,
                        externalReference: $tx->external_reference,
                        amountMinor: (int) ($payload['paid_amount'] ?? $tx->amount_minor),
                        businessDate: $businessDate,
                        transactionId: (int) $tx->id
                    );

                    $folioEntryId = $entry->id;
                    $meta['folio_entry_id'] = $entry->id;

                    if ($wasClosed || $folio->status === 'closed') {
                        $meta['late_payment'] = true;
                        AuditLog::create([
                            'tenant_id' => $tx->tenant_id,
                            'actor_id' => null,
                            'action' => 'payment.received_after_close',
                            'auditable_type' => PaymentTransaction::class,
                            'auditable_id' => $tx->id,
                            'metadata' => [
                                'external_reference' => $tx->external_reference,
                                'folio_id' => $folio->id,
                                'folio_status' => $folio->status,
                                'previous_status' => $previousStatus,
                                'amount_minor' => (int) ($payload['paid_amount'] ?? $tx->amount_minor),
                            ],
                        ]);
                    }
                }
            }

            $updates['metadata'] = $meta;
            $tx->update($updates);

            PaymentWebhookEvent::create([
                'provider' => $adapter->provider(),
                'event_id' => $eventId,
                'payload_hash' => hash('sha256', $rawPayload),
                'status' => 'processed',
                'processed_at' => now(),
            ]);

            return [
                'idempotent_skip' => false,
                'transaction_id' => $tx->id,
                'status' => $tx->status,
                'folio_id' => $tx->folio_id,
                'folio_entry_id' => $folioEntryId,
            ];
        });
    }
}

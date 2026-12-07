<?php

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Services\Payments\PaymentGatewayService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PaymentGatewayTest extends TestCase
{
    use RefreshDatabase;

    private function createFolio(Property $property): Folio
    {
        $guest = Guest::create([
            'tenant_id' => $property->tenant_id,
            'first_name' => 'Budi',
            'last_name' => 'Santoso',
        ]);

        $code = 'KSN-' . Str::upper(Str::random(6));

        $reservation = Reservation::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'confirmation_code' => $code,
            'primary_guest_id' => $guest->id,
            'status' => 'confirmed',
            'check_in_date' => '2026-12-10',
            'check_out_date' => '2026-12-12',
            'currency_code' => 'IDR',
            'estimated_total_minor' => 3_500_000,
            'source' => 'direct',
        ]);

        return Folio::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'reservation_id' => $reservation->id,
            'folio_number' => 'FOL-' . $code,
            'currency_code' => 'IDR',
            'status' => 'open',
        ]);
    }

    private function createProperty(): Property
    {
        $tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Payment Group',
            'slug' => 'kala-pay-' . Str::random(5),
        ]);

        return Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Sanur',
            'code' => 'KSN-' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    public function test_xendit_invoice_creation_and_idempotent_webhook_settlement(): void
    {
        $property = $this->createProperty();
        $folio = $this->createFolio($property);
        $service = app(PaymentGatewayService::class);

        $tx = $service->createInvoice(
            property: $property,
            provider: 'xendit',
            amountMinor: 3_500_000,
            currency: 'IDR',
            folioId: $folio->id,
            customer: ['name' => 'Budi Santoso', 'email' => 'budi@example.com']
        );

        $this->assertSame('xendit', $tx->provider);
        $this->assertSame('pending', $tx->status);
        $this->assertStringStartsWith('https://checkout.xendit.co/web/', $tx->checkout_url);

        $payload = [
            'external_reference' => $tx->external_reference,
            'status' => 'paid',
        ];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $headers = ['X-Callback-Token' => 'kala-xendit-dev-token'];

        // First webhook settles the transaction
        $first = $service->handleWebhook('xendit', 'evt_xnd_001', $raw, $headers, $payload);
        $this->assertFalse($first['idempotent_skip']);
        $this->assertSame('paid', $first['status']);

        $tx->refresh();
        $this->assertSame('paid', $tx->status);
        $this->assertNotNull($tx->paid_at);
        $this->assertTrue($tx->metadata['folio_settlement_ready']);

        // Duplicate webhook with same event_id is safely skipped (idempotent)
        $duplicate = $service->handleWebhook('xendit', 'evt_xnd_001', $raw, $headers, $payload);
        $this->assertTrue($duplicate['idempotent_skip']);
        $this->assertSame('already_processed', $duplicate['status']);
    }

    public function test_flywire_international_payment_and_hmac_signature_verification(): void
    {
        $property = $this->createProperty();
        $service = app(PaymentGatewayService::class);

        $tx = $service->createInvoice(
            property: $property,
            provider: 'flywire',
            amountMinor: 450_00, // USD 450.00
            currency: 'USD',
            // Tidak ditautkan ke folio: konversi USD -> folio IDR belum didukung.
            folioId: null,
            customer: ['name' => 'Emma Watson', 'country' => 'GB']
        );

        $this->assertSame('flywire', $tx->provider);
        $this->assertSame('USD', $tx->currency);
        $this->assertStringStartsWith('https://pay.flywire.com/checkout/', $tx->checkout_url);

        $payload = [
            'external_reference' => $tx->external_reference,
            'status' => 'paid',
        ];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $raw, 'kala-flywire-dev-secret');

        $result = $service->handleWebhook(
            'flywire',
            'evt_fw_001',
            $raw,
            ['X-Flywire-Signature' => $sig],
            $payload
        );

        $this->assertFalse($result['idempotent_skip']);
        $this->assertSame('paid', $result['status']);
    }

    public function test_invalid_webhook_signature_is_rejected_and_fails_closed(): void
    {
        $property = $this->createProperty();
        $service = app(PaymentGatewayService::class);

        $tx = $service->createInvoice($property, 'xendit', 1_000_000, 'IDR');
        $payload = ['external_reference' => $tx->external_reference, 'status' => 'paid'];
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('Invalid webhook signature');

        $service->handleWebhook('xendit', 'evt_bad_sig', $raw, ['X-Callback-Token' => 'wrong-token'], $payload);
    }

    public function test_http_xendit_webhook_auto_posts_to_folio_ledger_and_settles_folio(): void
    {
        $property = $this->createProperty();

        $guest = Guest::create([
            'tenant_id' => $property->tenant_id,
            'first_name' => 'Putu',
            'last_name' => 'Mahendra',
            'email' => 'putu@example.com',
        ]);

        $res = Reservation::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'confirmation_code' => 'KSN-WEB01',
            'primary_guest_id' => $guest->id,
            'status' => 'checked_in',
            'check_in_date' => '2026-12-10',
            'check_out_date' => '2026-12-12',
            'currency_code' => 'IDR',
            'estimated_total_minor' => 500_000,
            'source' => 'direct',
        ]);

        $folio = Folio::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'reservation_id' => $res->id,
            'folio_number' => 'FOL-KSN-WEB01',
            'currency_code' => 'IDR',
            'status' => 'open',
        ]);

        FolioEntry::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'folio_id' => $folio->id,
            'business_date' => '2026-12-10',
            'entry_type' => 'addon',
            'description' => 'Airport Pickup',
            'amount_minor' => 500_000,
            'currency_code' => 'IDR',
        ]);

        $tx = app(PaymentGatewayService::class)->createInvoice(
            property: $property,
            provider: 'xendit',
            amountMinor: 500_000,
            currency: 'IDR',
            folioId: $folio->id
        );

        $response = $this->postJson('/webhooks/payments/xendit', [
            'event_id' => 'evt_http_001',
            'external_reference' => $tx->external_reference,
            'status' => 'paid',
            'paid_amount' => 500_000,
        ], [
            'X-Callback-Token' => 'kala-xendit-dev-token',
        ]);

        $response->assertOk()
            ->assertJson([
                'idempotent_skip' => false,
                'status' => 'paid',
                'folio_id' => $folio->id,
            ]);

        $folioFresh = Folio::withoutGlobalScopes()->findOrFail($folio->id);
        $balance = (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->sum('amount_minor');

        $this->assertSame('settled', $folioFresh->status);
        $this->assertSame(0, $balance);
    }
}

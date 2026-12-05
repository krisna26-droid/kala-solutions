<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\DirectBookingConfirmationMail;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Payments\PaymentGatewayService;
use App\Services\Security\RbacSetupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class FlywireAndBookingEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_per_property_flywire_credentials_encrypt_and_call_payment_api(): void
    {
        RbacSetupService::sync();

        $tenant = Tenant::create(['name' => 'Kala Intl Group', 'slug' => 'kala-intl-group', 'status' => 'active']);
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Seminyak',
            'code' => 'KSM',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);

        $owner = User::factory()->create(['tenant_id' => $tenant->id]);
        app(PermissionRegistrar::class)->setPermissionsTeamId($tenant->id);
        $owner->assignRole('owner');

        $csrf = 'fw-csrf-token';
        $this->actingAs($owner)
            ->withSession(['_token' => $csrf, 'active_property_id' => $property->id])
            ->post('/settings/payment-gateways', [
                '_token' => $csrf,
                'provider' => 'flywire',
                'mode' => 'sandbox',
                'base_url' => 'https://payment-api.flywire.com',
                'secret_key' => 'fw_test_secret_key_2026',
                'webhook_token' => 'fw-hmac-webhook-secret-2026',
                'is_active' => true,
            ], ['X-CSRF-TOKEN' => $csrf])
            ->assertRedirect();

        $row = DB::table('property_payment_gateways')
            ->where('property_id', $property->id)
            ->where('provider', 'flywire')
            ->first();
        $this->assertNotNull($row);
        $this->assertNotSame('fw_test_secret_key_2026', $row->secret_key_encrypted);

        $this->actingAs($owner)
            ->withSession(['active_property_id' => $property->id])
            ->get('/settings')
            ->assertOk()
            ->assertDontSee('fw_test_secret_key_2026')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('paymentGateways.1.provider', 'flywire')
                ->where('paymentGateways.1.has_secret_key', true)
            );

        Http::fake([
            'https://payment-api.flywire.com/payments/v1/payment_requests' => Http::response([
                'id' => 'fw_req_987654',
                'checkout_url' => 'https://pay.flywire.com/p/fw_req_987654',
                'expires_at' => '2026-12-07T12:00:00.000Z',
            ], 200),
        ]);

        $tx = app(PaymentGatewayService::class)->createInvoice(
            property: $property,
            provider: 'flywire',
            amountMinor: 50_000,
            currency: 'USD',
            folioId: null,
            customer: ['name' => 'Liam Mercer', 'email' => 'liam@example.com']
        );

        $this->assertSame('https://pay.flywire.com/p/fw_req_987654', $tx->checkout_url);
        Http::assertSent(fn ($req) => $req->url() === 'https://payment-api.flywire.com/payments/v1/payment_requests'
            && $req['currency'] === 'USD'
            && $req['amount'] === 50_000
        );
    }

    public function test_direct_booking_checkout_sends_confirmation_email_to_guest(): void
    {
        Mail::fake();

        $tenant = Tenant::create(['name' => 'Kala Mail Group', 'slug' => 'kala-mail-group', 'status' => 'active']);
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Nusa Dua',
            'code' => 'KND',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $rt = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'SUT',
            'name' => 'Ocean Suite',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_200_000,
        ]);
        Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $rt->id,
            'room_number' => '301',
            'is_active' => true,
        ]);

        $csrf = 'mail-book-csrf';
        $this->withSession(['_token' => $csrf])
            ->post('/book/KND/checkout', [
                '_token' => $csrf,
                'room_type_id' => $rt->id,
                'check_in_date' => '2026-12-15',
                'check_out_date' => '2026-12-16',
                'adults' => 2,
                'first_name' => 'Putu',
                'last_name' => 'Wijaya',
                'email' => 'putu.wijaya@example.com',
            ], ['X-CSRF-TOKEN' => $csrf])
            ->assertRedirect();

        $reservation = Reservation::withoutGlobalScopes()->where('property_id', $property->id)->firstOrFail();

        Mail::assertSent(DirectBookingConfirmationMail::class, function (DirectBookingConfirmationMail $mail) use ($reservation) {
            return $mail->hasTo('putu.wijaya@example.com')
                && $mail->reservation->id === $reservation->id;
        });
    }
}

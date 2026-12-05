<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\Tenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class DirectBookingEngineTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_guest_can_search_book_receive_per_property_xendit_link_and_settle_via_webhook(): void
    {
        Event::fake([TapeChartUpdated::class]);

        $tenant = Tenant::create(['name' => 'Kala Direct Group', 'slug' => 'kala-direct-group', 'status' => 'active']);
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Surya Ubud Boutique Suites',
            'code' => 'SUB',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);

        // Bali compound taxes: 10% service + 11% PB1 compound = 22.1%
        TaxRule::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'SVC',
            'name' => 'Service Charge 10%',
            'rate_bps' => 1000,
            'is_compound' => false,
            'is_inclusive' => false,
            'calculation_order' => 1,
            'is_active' => true,
        ]);
        TaxRule::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'PB1',
            'name' => 'PB1 Tax 11%',
            'rate_bps' => 1100,
            'is_compound' => true,
            'is_inclusive' => false,
            'calculation_order' => 2,
            'is_active' => true,
        ]);

        $roomType = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'PVL',
            'name' => 'Pool Villa',
            'max_occupancy' => 2,
            'base_rate_minor' => 2_000_000,
            'currency_code' => 'IDR',
        ]);
        // Only 1 physical room to verify anti-overbooking on second booking
        Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'room_number' => 'V01',
            'is_active' => true,
        ]);

        $ratePlan = RatePlan::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $roomType->id,
            'code' => 'BAR',
            'name' => 'Best Available Breakfast',
            'meal_plan' => 'BB',
            'base_rate_minor' => 2_000_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 400_000,
            'is_active' => true,
        ]);

        PropertyPaymentGateway::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'provider' => 'xendit',
            'mode' => 'sandbox',
            'base_url' => 'https://api.xendit.co',
            'secret_key_encrypted' => 'xnd_development_sub_key_777',
            'webhook_token_encrypted' => 'sub-direct-webhook-secret',
            'is_active' => true,
        ]);

        // 1. Public availability page renders without login with Bali compound tax total (2 nights * 2M * 1.221 = 4,884,000)
        $this->get('/book/SUB?check_in=2026-12-10&check_out=2026-12-12&adults=2')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/Book')
                ->where('property.code', 'SUB')
                ->where('offers.0.available_units', 1)
                ->where('offers.0.plans.0.bookable', true)
                ->where('offers.0.plans.0.total_minor', 4_884_000)
            );

        // 2. Guest submits direct checkout -> creates reservation, folio + Bali taxes, Xendit invoice & broadcasts TapeChartUpdated
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response([
                'id' => 'inv_direct_sub_001',
                'invoice_url' => 'https://checkout-staging.xendit.co/web/inv_direct_sub_001',
                'expiry_date' => '2026-12-06T12:00:00.000Z',
                'status' => 'PENDING',
            ], 200),
        ]);

        $csrf = 'direct-book-csrf';
        $checkoutRes = $this->withSession(['_token' => $csrf])
            ->post('/book/SUB/checkout', [
                '_token' => $csrf,
                'room_type_id' => $roomType->id,
                'rate_plan_id' => $ratePlan->id,
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
                'adults' => 2,
                'first_name' => 'Ayu',
                'last_name' => 'Lestari',
                'email' => 'ayu@example.com',
                'phone' => '+628123456789',
                'nationality_code' => 'ID',
            ], ['X-CSRF-TOKEN' => $csrf]);

        $reservation = Reservation::withoutGlobalScopes()->where('property_id', $property->id)->firstOrFail();
        $checkoutRes->assertRedirect("/book/SUB/confirmation/{$reservation->confirmation_code}");

        Http::assertSent(fn ($req) => $req->url() === 'https://api.xendit.co/v2/invoices'
            && $req['amount'] === 4_884_000
        );
        Event::assertDispatched(TapeChartUpdated::class, fn ($e) => $e->propertyId === $property->id && $e->action === 'direct_booking_created');

        // 3. Confirmation page shows unpaid balance + Xendit checkout URL
        $this->get("/book/SUB/confirmation/{$reservation->confirmation_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/BookingConfirmation')
                ->where('booking.total_minor', 4_884_000)
                ->where('booking.balance_minor', 4_884_000)
                ->where('booking.is_paid', false)
                ->where('payment.checkout_url', 'https://checkout-staging.xendit.co/web/inv_direct_sub_001')
            );

        // 4. Availability now reflects 0 rooms left for overlapping dates
        $this->get('/book/SUB?check_in=2026-12-10&check_out=2026-12-12&adults=2')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('offers.0.available_units', 0)
                ->where('offers.0.plans.0.bookable', false)
            );

        // 5. Xendit webhook settles the folio -> confirmation page now reflects Paid in Full (balance 0)
        $tx = PaymentTransaction::withoutGlobalScopes()->where('property_id', $property->id)->firstOrFail();
        $this->postJson('/webhooks/payments/xendit/SUB', [
            'id' => 'inv_direct_sub_001',
            'external_id' => $tx->external_reference,
            'status' => 'PAID',
            'paid_amount' => 4_884_000,
        ], [
            'X-Callback-Token' => 'sub-direct-webhook-secret',
            'X-Webhook-Event-Id' => 'evt-direct-sub-paid',
        ])->assertOk()->assertJsonPath('status', 'paid');

        $this->get("/book/SUB/confirmation/{$reservation->confirmation_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('booking.paid_minor', 4_884_000)
                ->where('booking.balance_minor', 0)
                ->where('booking.is_paid', true)
            );
    }

    public function test_direct_booking_enforces_stop_sell_and_blocks_suspended_tenants(): void
    {
        $tenant = Tenant::create(['name' => 'Restriction Villa Group', 'slug' => 'restriction-villa', 'status' => 'active']);
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Canggu Retreat',
            'code' => 'CGR',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $rt = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'STD',
            'name' => 'Standard',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        Room::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $rt->id,
            'room_number' => '201',
            'is_active' => true,
        ]);
        $rp = RatePlan::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $rt->id,
            'code' => 'BAR',
            'name' => 'BAR',
            'meal_plan' => 'RO',
            'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 200_000,
            'is_active' => true,
        ]);

        RateRestriction::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'rate_plan_id' => $rp->id,
            'stay_date' => '2026-12-20',
            'stop_sell' => true,
        ]);

        // Stop-sell prevents booking on 2026-12-20
        $this->get('/book/CGR?check_in=2026-12-20&check_out=2026-12-22&adults=2')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('offers.0.plans.0.bookable', false)
            );

        // Suspended tenant returns 404 on public booking engine
        $tenant->update(['status' => 'suspended']);
        $this->get('/book/CGR')->assertNotFound();
    }
}

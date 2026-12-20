<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\BookingPolicy;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Services\Payments\PaymentGatewayService;
use App\Support\ReservationTotals;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Local demos and QA without gateway keys: when PAYMENTS_LOCAL_CHECKOUT is on (never in
 * production), a simulated payment link opens a local checkout page instead of a gateway URL that
 * does not exist. Paying there settles the transaction through the same path a gateway webhook
 * takes, so the folio, the booking totals and the confirmation page show it the same way.
 */
class LocalSimulatedCheckoutTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'local-checkout-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();
        Http::preventStrayRequests();
        config(['services.payments.local_checkout' => true]);

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Local', 'slug' => 'kala-lc-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Kala Demo Villas', 'code' => 'LC' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar', 'currency_code' => 'IDR', 'current_business_date' => '2026-12-05',
        ]);
        $this->roomType = RoomType::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'VIL', 'name' => 'Pool Villa', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000, 'currency_code' => 'IDR',
        ]);
        Room::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id, 'room_number' => 'P01', 'is_active' => true,
        ]);
        $policy = BookingPolicy::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'name' => 'Flexible',
            'free_cancellation_days' => 3, 'cancellation_penalty_type' => 'first_night',
            'no_show_penalty_type' => 'first_night', 'deposit_type' => 'percent', 'deposit_percent' => 30, 'is_default' => false,
        ]);
        $this->plan = RatePlan::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->roomType->id,
            'code' => 'FLEX', 'name' => 'Flexible', 'meal_plan' => 'BB', 'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true, 'booking_policy_id' => $policy->id,
        ]);
        PropertyPaymentGateway::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'provider' => 'xendit', 'mode' => 'simulated',
            'base_url' => 'https://api.xendit.co', 'is_active' => true,
        ]);
    }

    private function book(): Reservation
    {
        $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN, 'room_type_id' => $this->roomType->id, 'rate_plan_id' => $this->plan->id,
                'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2,
                'first_name' => 'Made', 'last_name' => 'Ayu', 'email' => 'made@guest.test',
            ], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertSessionHasNoErrors();

        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->latest('id')->firstOrFail();
    }

    private function transaction(): PaymentTransaction
    {
        return PaymentTransaction::withoutGlobalScopes()->where('property_id', $this->property->id)->latest('id')->firstOrFail();
    }

    private function postAction(string $reference, string $action)
    {
        return $this->withSession(['_token' => self::TOKEN])
            ->post("/payments/simulated/{$reference}/{$action}", ['_token' => self::TOKEN], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function paymentsOn(Reservation $reservation): int
    {
        $folios = Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->pluck('id');

        return (int) FolioEntry::withoutGlobalScopes()->whereIn('folio_id', $folios)->where('entry_type', 'payment_online')->count();
    }

    public function test_a_simulated_link_opens_a_local_checkout_that_settles_like_a_webhook(): void
    {
        $reservation = $this->book();
        $tx = $this->transaction();
        $this->assertSame(600_000, (int) $tx->amount_minor);
        $this->assertSame(url("/payments/simulated/{$tx->external_reference}"), $tx->checkout_url);

        $this->get("/payments/simulated/{$tx->external_reference}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Public/SimulatedPayment')
                ->where('payment.reference', $tx->external_reference)
                ->where('payment.amount_minor', 600_000)
                ->where('payment.currency', 'IDR')
                ->where('payment.status', 'pending')
                ->where('payment.provider', 'xendit')
                ->where('payment.property_name', 'Kala Demo Villas')
                ->where('payment.guest_name', 'Made Ayu'));

        $this->postAction($tx->external_reference, 'pay')
            ->assertRedirect("/book/{$this->property->code}/confirmation/{$reservation->confirmation_code}");

        $this->assertSame('paid', $tx->fresh()->status);
        $this->assertNotNull($tx->fresh()->paid_at);
        $this->assertSame(1, $this->paymentsOn($reservation));
        $this->assertSame(600_000, app(TenantContext::class)->runAs($this->tenant, fn () => ReservationTotals::for($reservation->fresh())['paid_minor']));

        // Paying twice records the money once.
        $this->postAction($tx->external_reference, 'pay');
        $this->assertSame(1, $this->paymentsOn($reservation));

        $this->get("/book/{$this->property->code}/confirmation/{$reservation->confirmation_code}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payment.status', 'paid')
                ->where('booking.paid_minor', 600_000));
    }

    public function test_a_simulated_link_can_be_left_to_expire(): void
    {
        $reservation = $this->book();
        $tx = $this->transaction();

        $this->postAction($tx->external_reference, 'expire')->assertRedirect();

        $this->assertSame('expired', $tx->fresh()->status);
        $this->assertSame(0, $this->paymentsOn($reservation));
        $this->get("/payments/simulated/{$tx->external_reference}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('payment.status', 'expired'));
    }

    public function test_the_local_checkout_stays_off_unless_enabled_and_never_runs_in_production(): void
    {
        // Off: simulated links keep their gateway-shaped address and the local page does not exist.
        config(['services.payments.local_checkout' => false]);
        $this->book();
        $offTx = $this->transaction();
        $this->assertStringStartsWith('https://checkout.xendit.co/web/', $offTx->checkout_url);
        $this->get("/payments/simulated/{$offTx->external_reference}")->assertNotFound();
        $this->postAction($offTx->external_reference, 'pay')->assertNotFound();
        $this->assertSame('pending', $offTx->fresh()->status);

        // On, but a link that was not made by the local checkout is never settled by it.
        config(['services.payments.local_checkout' => true]);
        $this->get("/payments/simulated/{$offTx->external_reference}")->assertNotFound();
        $this->postAction($offTx->external_reference, 'pay')->assertNotFound();
        $this->assertSame('pending', $offTx->fresh()->status);

        // Production ignores the setting entirely.
        $localTx = app(TenantContext::class)->runAs($this->tenant, fn () => app(PaymentGatewayService::class)
            ->createInvoice($this->property, 'xendit', 100_000));
        $this->app['env'] = 'production';
        $this->get("/payments/simulated/{$localTx->external_reference}")->assertNotFound();
        $this->postAction($localTx->external_reference, 'pay')->assertNotFound();
        $this->assertSame('pending', $localTx->fresh()->status);
        $prodTx = app(TenantContext::class)->runAs($this->tenant, fn () => app(PaymentGatewayService::class)
            ->createInvoice($this->property, 'xendit', 100_000));
        $this->assertStringStartsWith('https://checkout.xendit.co/web/', $prodTx->checkout_url);
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Mail\DirectBookingConfirmationMail;
use App\Models\BookingPolicy;
use App\Models\FolioEntry;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Finance\FolioService;
use App\Support\ReservationTotals;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C1.5b: the booking engine shows the property's terms before the guest pays and collects
 * only the deposit those terms ask for. The rest of the stay stays open on the folio.
 */
class DepositPolicyTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'deposit-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $ratePlan;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Deposit Group', 'slug' => 'kala-deposit-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Sidemen',
            'code' => 'SDM' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $this->roomType = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'RIC',
            'name' => 'Rice Field Suite',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
            'currency_code' => 'IDR',
        ]);
        Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'room_number' => 'S01',
            'is_active' => true,
        ]);
        $this->ratePlan = RatePlan::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'code' => 'BAR',
            'name' => 'Room Only',
            'meal_plan' => 'RO',
            'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2,
            'extra_person_rate_minor' => 0,
            'is_active' => true,
        ]);
        PropertyPaymentGateway::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'provider' => 'xendit',
            'mode' => 'sandbox',
            'base_url' => 'https://api.xendit.co',
            'secret_key_encrypted' => 'xnd_development_deposit_key',
            'webhook_token_encrypted' => 'deposit-webhook-secret',
            'is_active' => true,
        ]);
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response([
                'id' => 'inv_deposit_001',
                'invoice_url' => 'https://checkout-staging.xendit.co/web/inv_deposit_001',
                'expiry_date' => '2026-12-06T12:00:00.000Z',
                'status' => 'PENDING',
            ], 200),
        ]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function policy(array $overrides = []): BookingPolicy
    {
        return BookingPolicy::create(array_merge([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'name' => 'Flexible Sidemen',
            'description' => 'Free cancellation until 3 days before arrival.',
            'free_cancellation_days' => 3,
            'cancellation_penalty_type' => 'first_night',
            'no_show_penalty_type' => 'full_stay',
            'deposit_type' => 'percent',
            'deposit_percent' => 30,
            'is_default' => true,
        ], $overrides));
    }

    private function checkout(): Reservation
    {
        $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN,
                'room_type_id' => $this->roomType->id,
                'rate_plan_id' => $this->ratePlan->id,
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
                'adults' => 2,
                'first_name' => 'Nyoman',
                'last_name' => 'Sari',
                'email' => 'nyoman@guest.test',
            ], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertRedirect();

        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->latest('id')->firstOrFail();
    }

    private function confirmationPage(Reservation $reservation)
    {
        return $this->get("/book/{$this->property->code}/confirmation/{$reservation->confirmation_code}")->assertOk();
    }

    public function test_owner_sets_the_deposit_terms(): void
    {
        $owner = new User;
        $owner->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'email' => 'owner.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($owner, 'owner');

        $payload = [
            'name' => 'Deposit 30',
            'free_cancellation_days' => 3,
            'cancellation_penalty_type' => 'first_night',
            'no_show_penalty_type' => 'full_stay',
            'deposit_type' => 'percent',
        ];
        $post = fn (array $data) => $this->actingAs($owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post('/settings/booking-policy', ['_token' => self::TOKEN] + $data, ['X-CSRF-TOKEN' => self::TOKEN]);

        $post($payload)->assertSessionHasErrors('deposit_percent');
        $post($payload + ['deposit_percent' => 30])->assertSessionHasNoErrors();

        $policy = BookingPolicy::withoutGlobalScopes()->where('property_id', $this->property->id)->firstOrFail();
        $this->assertSame('percent', $policy->deposit_type);
        $this->assertSame(30, (int) $policy->deposit_percent);
    }

    public function test_booking_page_shows_the_terms_and_the_amount_due_now(): void
    {
        $this->policy();

        $this->get("/book/{$this->property->code}?check_in=2026-12-10&check_out=2026-12-12&adults=2")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('policy.name', 'Flexible Sidemen')
                ->where('policy.free_cancellation_days', 3)
                ->where('policy.deposit_type', 'percent')
                ->where('policy.deposit_percent', 30)
                ->where('offers.0.plans.0.total_minor', 2_000_000)
                ->where('offers.0.plans.0.deposit_due_minor', 600_000));
    }

    public function test_checkout_charges_only_the_deposit_and_leaves_the_rest_on_the_folio(): void
    {
        $this->policy();
        $reservation = $this->checkout();

        Http::assertSent(fn ($request) => $request->url() === 'https://api.xendit.co/v2/invoices' && $request['amount'] === 600_000);

        $this->confirmationPage($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('booking.total_minor', 2_000_000)
            ->where('booking.deposit_minor', 600_000)
            ->where('booking.balance_minor', 2_000_000)
            ->where('payment.amount_minor', 600_000)
            ->where('policy.name', 'Flexible Sidemen'));
    }

    public function test_pay_at_property_terms_create_no_payment_link(): void
    {
        $this->policy(['deposit_type' => 'none', 'deposit_percent' => null]);
        $reservation = $this->checkout();

        Http::assertNothingSent();
        $this->assertSame(0, PaymentTransaction::withoutGlobalScopes()->count());
        $this->assertSame('confirmed', $reservation->status);

        $this->confirmationPage($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('booking.deposit_minor', 0)
            ->where('booking.balance_minor', 2_000_000)
            ->where('payment', null));
    }

    public function test_without_a_policy_the_full_stay_is_charged_as_before(): void
    {
        $reservation = $this->checkout();

        Http::assertSent(fn ($request) => $request['amount'] === 2_000_000);
        $this->confirmationPage($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('booking.deposit_minor', 2_000_000)
            ->where('policy', null));
    }

    public function test_confirmation_email_states_the_deposit_and_the_terms(): void
    {
        $this->policy();
        $this->checkout();

        Mail::assertSent(DirectBookingConfirmationMail::class, function (DirectBookingConfirmationMail $mail): bool {
            $html = $mail->render();

            return $mail->depositMinor === 600_000
                && str_contains($html, 'Flexible Sidemen')
                && str_contains($html, '600,000');
        });
    }

    public function test_reservation_page_shows_deposit_required_and_paid(): void
    {
        $this->withoutVite();
        $this->policy();
        $reservation = $this->checkout();
        $tx = PaymentTransaction::withoutGlobalScopes()->where('property_id', $this->property->id)->firstOrFail();

        $this->postJson("/webhooks/payments/xendit/{$this->property->code}", [
            'id' => 'inv_deposit_001',
            'external_id' => $tx->external_reference,
            'status' => 'PAID',
            'paid_amount' => 600_000,
        ], [
            'X-Callback-Token' => 'deposit-webhook-secret',
            'X-Webhook-Event-Id' => 'evt-deposit-paid',
        ])->assertOk();

        $staff = new User;
        $staff->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Front Desk',
            'email' => 'fd.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($staff, 'front_desk');

        $this->actingAs($staff)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('deposit.required_minor', 600_000)
                ->where('deposit.paid_minor', 600_000)
                ->where('deposit.is_met', true));

        // A payment that is undone with a reversal is no longer paid, for staff and for the guest.
        app(TenantContext::class)->runAs($this->tenant, function () use ($staff): void {
            $payment = FolioEntry::query()->where('entry_type', 'payment_online')->sole();
            app(FolioService::class)->reverseEntry($payment, 'Posted to the wrong booking', $staff->id);
        });
        $this->actingAs($staff)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('deposit.paid_minor', 0)
                ->where('deposit.is_met', false));

        $totals = ReservationTotals::for($reservation->fresh());
        $this->assertSame(0, $totals['paid_minor']);
        $this->assertSame(2_000_000, $totals['total_minor']);
        $this->assertSame(2_000_000, $totals['balance_minor']);
    }
}

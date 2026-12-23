<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Http\Controllers\GuestBookingController;
use App\Mail\DirectBookingConfirmationMail;
use App\Mail\DirectBookingDateChangeMail;
use App\Models\AuditLog;
use App\Models\BookingPolicy;
use App\Models\Folio;
use App\Models\PaymentTransaction;
use App\Models\PromoCode;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\ReservationRoomRate;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * C8.4 step 3: from the signed manage page a guest moves their own booking to other dates.
 * Only bookings made on the booking engine, on a rate with free cancellation and still inside
 * that free window, can be changed online; everything else goes to the property. Every night of
 * the new stay is priced at today's price of the plan it was booked on, a promo stays when it
 * still fits the new stay, and when the deposit for the new total is more than what was paid the
 * guest gets a payment link for the difference. The guest sees the new price before confirming.
 */
class GuestChangeDatesTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'guest-dates-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $flex;

    private RatePlan $nonRefundable;

    private int $invoiceCount = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Dates', 'slug' => 'kala-dt-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Kala Bingin', 'code' => 'DT' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar', 'currency_code' => 'IDR', 'current_business_date' => '2026-12-05',
        ]);
        $this->roomType = RoomType::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'VIL', 'name' => 'Pool Villa', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000, 'currency_code' => 'IDR',
        ]);
        foreach (['P01', 'P02'] as $number) {
            Room::withoutGlobalScopes()->create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->roomType->id, 'room_number' => $number, 'is_active' => true,
            ]);
        }

        $flexPolicy = BookingPolicy::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'name' => 'Flexible',
            'free_cancellation_days' => 3, 'cancellation_penalty_type' => 'first_night',
            'no_show_penalty_type' => 'first_night', 'deposit_type' => 'percent', 'deposit_percent' => 30, 'is_default' => false,
        ]);
        $strictPolicy = BookingPolicy::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'name' => 'Non-refundable',
            'free_cancellation_days' => null, 'cancellation_penalty_type' => 'full_stay',
            'no_show_penalty_type' => 'full_stay', 'deposit_type' => 'full_stay', 'is_default' => false,
        ]);
        $this->flex = RatePlan::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->roomType->id,
            'code' => 'FLEX', 'name' => 'Flexible', 'meal_plan' => 'BB', 'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true, 'booking_policy_id' => $flexPolicy->id,
        ]);
        $this->nonRefundable = RatePlan::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->roomType->id,
            'code' => 'NRF', 'name' => 'Non-refundable', 'meal_plan' => 'BB', 'base_rate_minor' => 900_000,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true, 'booking_policy_id' => $strictPolicy->id,
        ]);

        PropertyPaymentGateway::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'provider' => 'xendit', 'mode' => 'sandbox',
            'base_url' => 'https://api.xendit.co', 'secret_key_encrypted' => 'xnd_development_dates_key',
            'webhook_token_encrypted' => 'dates-webhook-secret', 'is_active' => true,
        ]);
        Http::fake([
            'https://api.xendit.co/v2/invoices' => function () {
                $id = 'inv_dates_' . (++$this->invoiceCount);

                return Http::response([
                    'id' => $id, 'invoice_url' => "https://checkout-staging.xendit.co/web/{$id}",
                    'expiry_date' => '2026-12-06T12:00:00.000Z', 'status' => 'PENDING',
                ], 200);
            },
            'https://api.xendit.co/*' => Http::response(['id' => 'inv_dates_x', 'status' => 'EXPIRED'], 200),
        ]);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function book(?RatePlan $plan = null, array $extra = []): Reservation
    {
        $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", $extra + [
                '_token' => self::TOKEN, 'room_type_id' => $this->roomType->id, 'rate_plan_id' => ($plan ?? $this->flex)->id,
                'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'adults' => 2,
                'first_name' => 'Made', 'last_name' => 'Ayu', 'email' => 'made@guest.test',
            ], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertSessionHasNoErrors();

        return Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->latest('id')->firstOrFail();
    }

    private function managePage(Reservation $reservation): TestResponse
    {
        return $this->get(GuestBookingController::manageUrl($this->property, $reservation))->assertOk();
    }

    /** @return array<string, mixed> */
    private function dateChange(Reservation $reservation): array
    {
        $props = $this->managePage($reservation)->viewData('page')['props'];
        $this->assertIsArray($props['date_change'] ?? null);

        return $props['date_change'];
    }

    private function quote(string $url, string $checkIn, string $checkOut): TestResponse
    {
        return $this->withSession(['_token' => self::TOKEN])->postJson($url, [
            '_token' => self::TOKEN, 'check_in_date' => $checkIn, 'check_out_date' => $checkOut,
        ], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function change(string $url, string $checkIn, string $checkOut, int $expectedTotal): TestResponse
    {
        return $this->withSession(['_token' => self::TOKEN])->post($url, [
            '_token' => self::TOKEN, 'check_in_date' => $checkIn, 'check_out_date' => $checkOut,
            'expected_total_minor' => $expectedTotal,
        ], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    /** A signed address the page would not offer, to prove the server refuses on its own. */
    private function signed(string $route, Reservation $reservation): string
    {
        return URL::temporarySignedRoute($route, now()->addHour(), [
            'propertyCode' => $this->property->code,
            'confirmationCode' => $reservation->confirmation_code,
        ], absolute: false);
    }

    /** @param list<string> $dates */
    private function bookedCount(array $dates): array
    {
        return RoomTypeDailyInventory::withoutGlobalScopes()
            ->where('room_type_id', $this->roomType->id)
            ->whereIn('stay_date', $dates)
            ->orderBy('stay_date')
            ->pluck('booked_count')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /** @return array<string, int> */
    private function lockedRates(Reservation $reservation): array
    {
        $room = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->firstOrFail();

        return ReservationRoomRate::withoutGlobalScopes()
            ->where('reservation_room_id', $room->id)
            ->orderBy('stay_date')
            ->get()
            ->mapWithKeys(fn ($rate) => [$rate->stay_date->toDateString() => (int) $rate->rate_minor])
            ->all();
    }

    /** @return list<array{0: string, 1: int, 2: string}> status, amount, gateway id */
    private function paymentLinks(Reservation $reservation): array
    {
        $folios = Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->pluck('id');

        return PaymentTransaction::withoutGlobalScopes()->whereIn('folio_id', $folios)->orderBy('id')->get()
            ->map(fn ($tx) => [$tx->status, (int) $tx->amount_minor, (string) $tx->provider_payment_id])
            ->all();
    }

    public function test_a_flexible_booking_inside_the_free_window_can_change_dates_online(): void
    {
        $reservation = $this->book();

        $this->managePage($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Public/ManageBooking')
            ->where('date_change.allowed', true)
            ->where('date_change.reason', null)
            ->where('date_change.min_check_in', '2026-12-05')
            ->where('date_change.max_nights', 30)
            ->where('date_change.free_until', '2026-12-07'));

        $dateChange = $this->dateChange($reservation);
        $this->assertIsString($dateChange['quote_url']);
        $this->assertIsString($dateChange['change_url']);
    }

    public function test_a_non_refundable_booking_is_sent_to_the_property(): void
    {
        $reservation = $this->book($this->nonRefundable);

        $dateChange = $this->dateChange($reservation);
        $this->assertFalse($dateChange['allowed']);
        $this->assertSame('terms', $dateChange['reason']);
        $this->assertStringContainsString('Kala Bingin', (string) $dateChange['message']);
        $this->assertNull($dateChange['quote_url']);
        $this->assertNull($dateChange['change_url']);

        $this->quote($this->signed('public.book.manage.dates.quote', $reservation), '2026-12-14', '2026-12-16')
            ->assertStatus(422)->assertJsonPath('reason', 'terms');
        $this->change($this->signed('public.book.manage.dates.change', $reservation), '2026-12-14', '2026-12-16', 1_800_000)
            ->assertSessionHasErrors('dates');

        $this->assertSame('2026-12-10', $reservation->fresh()->check_in_date->toDateString());
    }

    public function test_after_the_free_cancellation_deadline_the_guest_contacts_the_property(): void
    {
        $reservation = $this->book();
        $this->property->forceFill(['current_business_date' => '2026-12-08'])->save();

        $dateChange = $this->dateChange($reservation);
        $this->assertFalse($dateChange['allowed']);
        $this->assertSame('deadline', $dateChange['reason']);

        $this->quote($this->signed('public.book.manage.dates.quote', $reservation), '2026-12-14', '2026-12-16')
            ->assertStatus(422)->assertJsonPath('reason', 'deadline');
    }

    public function test_the_guest_sees_the_new_price_before_anything_changes(): void
    {
        $reservation = $this->book();
        // The plan costs more today than when the guest booked: every night of the new stay follows today's price.
        $this->flex->forceFill(['base_rate_minor' => 1_200_000])->save();

        $this->quote($this->dateChange($reservation)['quote_url'], '2026-12-14', '2026-12-17')
            ->assertOk()
            ->assertJsonPath('check_in_date', '2026-12-14')
            ->assertJsonPath('check_out_date', '2026-12-17')
            ->assertJsonPath('nights', 3)
            ->assertJsonPath('previous_total_minor', 2_000_000)
            ->assertJsonPath('total_minor', 3_600_000)
            ->assertJsonPath('deposit_minor', 1_080_000)
            ->assertJsonPath('paid_minor', 0)
            ->assertJsonPath('pay_now_minor', 1_080_000)
            ->assertJsonPath('free_until', '2026-12-11')
            ->assertJsonPath('nightly.0.date', '2026-12-14')
            ->assertJsonPath('nightly.0.rate_minor', 1_200_000);

        // Only a preview: the booking, its prices and the rooms sold are as before.
        $fresh = $reservation->fresh();
        $this->assertSame('2026-12-10', $fresh->check_in_date->toDateString());
        $this->assertSame(['2026-12-10' => 1_000_000, '2026-12-11' => 1_000_000], $this->lockedRates($reservation));
        $this->assertSame([1, 1], $this->bookedCount(['2026-12-10', '2026-12-11']));
        $this->assertSame([0, 0, 0], $this->bookedCount(['2026-12-14', '2026-12-15', '2026-12-16']));
    }

    public function test_confirming_moves_the_stay_and_asks_for_the_deposit_difference(): void
    {
        $reservation = $this->book();
        $this->assertSame([['pending', 600_000, 'inv_dates_1']], $this->paymentLinks($reservation));
        $this->flex->forceFill(['base_rate_minor' => 1_200_000])->save();

        $response = $this->change($this->dateChange($reservation)['change_url'], '2026-12-14', '2026-12-17', 3_600_000);
        $response->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertStringContainsString("/book/{$this->property->code}/manage/{$reservation->confirmation_code}?", (string) $response->headers->get('Location'));

        $fresh = $reservation->fresh();
        $this->assertSame('confirmed', $fresh->status);
        $this->assertSame('2026-12-14', $fresh->check_in_date->toDateString());
        $this->assertSame('2026-12-17', $fresh->check_out_date->toDateString());
        $this->assertSame(3_600_000, (int) $fresh->estimated_total_minor);
        $this->assertSame(['2026-12-14' => 1_200_000, '2026-12-15' => 1_200_000, '2026-12-16' => 1_200_000], $this->lockedRates($reservation));

        // The old nights are sold again, the new ones are taken, and the room follows.
        $this->assertSame([0, 0], $this->bookedCount(['2026-12-10', '2026-12-11']));
        $this->assertSame([1, 1, 1], $this->bookedCount(['2026-12-14', '2026-12-15', '2026-12-16']));
        $roomStay = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->firstOrFail();
        $this->assertSame(['2026-12-14', '2026-12-15', '2026-12-16'], RoomNight::withoutGlobalScopes()
            ->where('reservation_room_id', $roomStay->id)->orderBy('stay_date')->pluck('stay_date')
            ->map(fn ($d) => $d->toDateString())->all());

        // The old deposit link is closed; one link asks for the deposit of the new total.
        $this->assertSame([['canceled', 600_000, 'inv_dates_1'], ['pending', 1_080_000, 'inv_dates_2']], $this->paymentLinks($reservation));
        $this->managePage($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('booking.check_in_date', '2026-12-14')
            ->where('booking.total_minor', 3_600_000)
            ->where('payment.amount_minor', 1_080_000)
            ->where('payment.status', 'pending')
            ->where('payment.checkout_url', 'https://checkout-staging.xendit.co/web/inv_dates_2'));

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'reservation.dates_changed')->where('auditable_id', $reservation->id)->firstOrFail();
        $this->assertNull($audit->actor_id);
        $this->assertSame('guest', $audit->metadata['by']);
        $this->assertSame(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12'], $audit->metadata['from']);
        $this->assertSame(['check_in_date' => '2026-12-14', 'check_out_date' => '2026-12-17'], $audit->metadata['to']);
        // MySQL's JSON column may store keys in its own order, so compare by key, not by position.
        $this->assertEquals(['from' => 2_000_000, 'to' => 3_600_000], $audit->metadata['estimated_total_minor']);

        Mail::assertSent(DirectBookingDateChangeMail::class, fn (DirectBookingDateChangeMail $mail) => $mail->hasTo('made@guest.test')
            && $mail->previousCheckIn === '2026-12-10'
            && $mail->previousCheckOut === '2026-12-12'
            && $mail->reservation->check_in_date->toDateString() === '2026-12-14'
            && $mail->totalMinor === 3_600_000
            && $mail->payNowMinor === 1_080_000
            && $mail->paymentUrl === 'https://checkout-staging.xendit.co/web/inv_dates_2'
            && str_contains($mail->render(), 'Pay the deposit'));
        Event::assertDispatched(TapeChartUpdated::class, fn (TapeChartUpdated $event) => $event->action === 'guest_dates_changed');
    }

    public function test_a_paid_deposit_counts_and_only_the_difference_is_asked(): void
    {
        $reservation = $this->book();
        $this->asTenant(function () use ($reservation): void {
            $folio = app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
            app(FolioService::class)->recordPayment($folio, 'edc', 600_000, '2026-12-05');
        });

        $this->quote($this->dateChange($reservation)['quote_url'], '2026-12-10', '2026-12-13')
            ->assertOk()
            ->assertJsonPath('total_minor', 3_000_000)
            ->assertJsonPath('deposit_minor', 900_000)
            ->assertJsonPath('paid_minor', 600_000)
            ->assertJsonPath('pay_now_minor', 300_000);

        $this->change($this->dateChange($reservation)['change_url'], '2026-12-10', '2026-12-13', 3_000_000)->assertSessionHasNoErrors();

        $links = $this->paymentLinks($reservation);
        $this->assertSame(['pending', 300_000, 'inv_dates_2'], end($links));
        $this->assertSame(['2026-12-10' => 1_000_000, '2026-12-11' => 1_000_000, '2026-12-12' => 1_000_000], $this->lockedRates($reservation));
    }

    public function test_a_shorter_stay_already_covered_by_the_payment_needs_no_new_link(): void
    {
        $reservation = $this->book();
        $this->asTenant(function () use ($reservation): void {
            $folio = app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
            app(FolioService::class)->recordPayment($folio, 'edc', 600_000, '2026-12-05');
        });

        $this->quote($this->dateChange($reservation)['quote_url'], '2026-12-10', '2026-12-11')
            ->assertOk()
            ->assertJsonPath('total_minor', 1_000_000)
            ->assertJsonPath('deposit_minor', 300_000)
            ->assertJsonPath('pay_now_minor', 0);

        $this->change($this->dateChange($reservation)['change_url'], '2026-12-10', '2026-12-11', 1_000_000)->assertSessionHasNoErrors();

        // The unpaid booking link is closed and nothing new is asked.
        $this->assertSame([['canceled', 600_000, 'inv_dates_1']], $this->paymentLinks($reservation));
        Mail::assertSent(DirectBookingDateChangeMail::class, fn (DirectBookingDateChangeMail $mail) => $mail->payNowMinor === 0 && $mail->paymentUrl === null);
    }

    public function test_a_promo_that_still_fits_the_new_stay_is_kept(): void
    {
        PromoCode::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'SURF10', 'name' => 'Surf week', 'discount_type' => 'percent', 'discount_value' => 10, 'min_nights' => 2,
        ]);
        $reservation = $this->book(extra: ['promo_code' => 'SURF10']);
        $this->assertSame(1_800_000, (int) $reservation->fresh()->estimated_total_minor);

        $this->quote($this->dateChange($reservation)['quote_url'], '2026-12-10', '2026-12-13')
            ->assertOk()
            ->assertJsonPath('total_minor', 2_700_000)
            ->assertJsonPath('promo.code', 'SURF10')
            ->assertJsonPath('promo.kept', true)
            ->assertJsonPath('promo.discount_minor', 300_000);

        $this->change($this->dateChange($reservation)['change_url'], '2026-12-10', '2026-12-13', 2_700_000)->assertSessionHasNoErrors();

        $fresh = $reservation->fresh();
        $this->assertSame('SURF10', $fresh->promo_snapshot['code']);
        $this->assertSame(300_000, (int) $fresh->promo_snapshot['discount_minor']);
        $this->assertSame(1, (int) PromoCode::withoutGlobalScopes()->where('code', 'SURF10')->value('times_used'));
        $this->assertSame(['2026-12-10' => 900_000, '2026-12-11' => 900_000, '2026-12-12' => 900_000], $this->lockedRates($reservation));
    }

    public function test_a_promo_that_no_longer_fits_is_dropped_and_its_use_given_back(): void
    {
        PromoCode::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'SURF10', 'name' => 'Surf week', 'discount_type' => 'percent', 'discount_value' => 10, 'min_nights' => 2,
        ]);
        $reservation = $this->book(extra: ['promo_code' => 'SURF10']);

        $this->quote($this->dateChange($reservation)['quote_url'], '2026-12-10', '2026-12-11')
            ->assertOk()
            ->assertJsonPath('total_minor', 1_000_000)
            ->assertJsonPath('promo.code', 'SURF10')
            ->assertJsonPath('promo.kept', false);

        $this->change($this->dateChange($reservation)['change_url'], '2026-12-10', '2026-12-11', 1_000_000)->assertSessionHasNoErrors();

        $fresh = $reservation->fresh();
        $this->assertNull($fresh->promo_code_id);
        $this->assertNull($fresh->promo_snapshot);
        $this->assertSame(0, (int) PromoCode::withoutGlobalScopes()->where('code', 'SURF10')->value('times_used'));
        $this->assertSame(['2026-12-10' => 1_000_000], $this->lockedRates($reservation));
    }

    public function test_sold_out_dates_are_refused_and_nothing_changes(): void
    {
        $reservation = $this->book();
        RoomTypeDailyInventory::withoutGlobalScopes()
            ->where('room_type_id', $this->roomType->id)
            ->where('stay_date', '2026-12-15')
            ->update(['booked_count' => 2]);

        $this->quote($this->dateChange($reservation)['quote_url'], '2026-12-14', '2026-12-16')
            ->assertStatus(422)->assertJsonPath('reason', 'unavailable');
        $this->change($this->dateChange($reservation)['change_url'], '2026-12-14', '2026-12-16', 2_000_000)
            ->assertSessionHasErrors('dates');

        $this->assertSame('2026-12-10', $reservation->fresh()->check_in_date->toDateString());
        $this->assertSame([1, 1], $this->bookedCount(['2026-12-10', '2026-12-11']));
        $this->assertSame([0, 2], $this->bookedCount(['2026-12-14', '2026-12-15']));
        $this->assertSame([['pending', 600_000, 'inv_dates_1']], $this->paymentLinks($reservation));
    }

    public function test_when_the_booked_room_is_taken_the_guest_gets_another_free_room_of_the_same_type(): void
    {
        $reservation = $this->book();
        $roomStay = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->firstOrFail();
        $first = Room::withoutGlobalScopes()->where('room_number', 'P01')->firstOrFail();
        $second = Room::withoutGlobalScopes()->where('room_number', 'P02')->firstOrFail();
        $this->assertSame($first->id, (int) $roomStay->room_id);

        RoomNight::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_id' => $first->id,
            'stay_date' => '2026-12-12', 'block_type' => 'ooo', 'reservation_room_id' => null,
        ]);

        $this->change($this->dateChange($reservation)['change_url'], '2026-12-11', '2026-12-13', 2_000_000)->assertSessionHasNoErrors();

        $this->assertSame($second->id, (int) $roomStay->fresh()->room_id);
        $this->assertSame(['2026-12-11', '2026-12-12'], RoomNight::withoutGlobalScopes()
            ->where('reservation_room_id', $roomStay->id)->where('room_id', $second->id)->orderBy('stay_date')->pluck('stay_date')
            ->map(fn ($d) => $d->toDateString())->all());
        $this->assertSame(0, RoomNight::withoutGlobalScopes()->where('reservation_room_id', $roomStay->id)->where('room_id', $first->id)->count());
        $this->assertSame([0, 1, 1], $this->bookedCount(['2026-12-10', '2026-12-11', '2026-12-12']));
    }

    public function test_a_price_that_moved_after_the_preview_is_never_charged_silently(): void
    {
        $reservation = $this->book();
        $url = $this->dateChange($reservation)['change_url'];

        // The guest saw 3 nights at 1,000,000; the plan went up before they confirmed.
        $this->flex->forceFill(['base_rate_minor' => 1_200_000])->save();
        $this->change($url, '2026-12-14', '2026-12-17', 3_000_000)->assertSessionHasErrors('dates');

        $fresh = $reservation->fresh();
        $this->assertSame('2026-12-10', $fresh->check_in_date->toDateString());
        $this->assertSame(2_000_000, (int) $fresh->estimated_total_minor);
        Mail::assertNotSent(DirectBookingDateChangeMail::class);
    }

    public function test_dates_the_guest_cannot_pick_are_refused(): void
    {
        $reservation = $this->book();
        $url = $this->dateChange($reservation)['quote_url'];

        $this->quote($url, '2026-12-04', '2026-12-06')->assertStatus(422)->assertJsonPath('reason', 'dates');
        $this->quote($url, '2026-12-10', '2026-12-12')->assertStatus(422)->assertJsonPath('reason', 'same');
        $this->quote($url, '2026-12-10', '2027-01-10')->assertStatus(422)->assertJsonPath('reason', 'dates');
        $this->quote($url, '2026-12-12', '2026-12-10')->assertStatus(422);
    }

    public function test_links_in_the_plain_text_emails_still_work_when_clicked(): void
    {
        $reservation = $this->book();
        $this->change($this->dateChange($reservation)['change_url'], '2026-12-14', '2026-12-16', 2_000_000)->assertSessionHasNoErrors();

        // A signed link escaped like HTML ("&amp;signature=") fails its signature in a text-only mail reader.
        foreach ([DirectBookingConfirmationMail::class, DirectBookingDateChangeMail::class] as $mailable) {
            Mail::assertSent($mailable, function ($mail): bool {
                $text = view($mail->content()->text, $mail->buildViewData())->render();
                $this->assertStringContainsString('&signature=', $text);
                $this->assertStringNotContainsString('&amp;', $text);

                return true;
            });
        }
    }

    public function test_the_booking_keeps_the_number_of_guests_it_was_priced_for(): void
    {
        $reservation = $this->book(extra: ['adults' => 1]);

        $this->assertSame(1, (int) $reservation->fresh()->adults);
    }
}

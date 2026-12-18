<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Http\Controllers\GuestBookingController;
use App\Mail\DirectBookingCancellationMail;
use App\Models\AuditLog;
use App\Models\BookingPolicy;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Property;
use App\Models\PropertyPaymentGateway;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * C8.4 step 2: from the signed manage page a guest cancels a booking they made on the booking
 * engine. Before confirming they see what the booking's own terms charge today, what they have
 * paid, and what is refunded or still owed. Cancelling releases the room, posts the fee, closes
 * open payment links and emails the guest. Stays already started, cancelled, or booked through
 * someone else (an OTA, the front desk) are not cancelled here.
 */
class GuestCancelBookingTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'guest-cancel-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private RatePlan $flex;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Cancel', 'slug' => 'kala-cx-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id, 'name' => 'Kala Bingin', 'code' => 'CX' . Str::upper(Str::random(4)),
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
        $policy = BookingPolicy::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'name' => 'Flexible',
            'free_cancellation_days' => 3, 'cancellation_penalty_type' => 'first_night',
            'no_show_penalty_type' => 'first_night', 'deposit_type' => 'percent', 'deposit_percent' => 30, 'is_default' => false,
        ]);
        $this->flex = RatePlan::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->roomType->id,
            'code' => 'FLEX', 'name' => 'Flexible', 'meal_plan' => 'BB', 'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true, 'booking_policy_id' => $policy->id,
        ]);
        PropertyPaymentGateway::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'provider' => 'xendit', 'mode' => 'sandbox',
            'base_url' => 'https://api.xendit.co', 'secret_key_encrypted' => 'xnd_development_cancel_key',
            'webhook_token_encrypted' => 'cancel-webhook-secret', 'is_active' => true,
        ]);
        Http::fake([
            'https://api.xendit.co/v2/invoices' => Http::response([
                'id' => 'inv_cancel_001', 'invoice_url' => 'https://checkout-staging.xendit.co/web/inv_cancel_001',
                'expiry_date' => '2026-12-06T12:00:00.000Z', 'status' => 'PENDING',
            ], 200),
            'https://api.xendit.co/*' => Http::response(['id' => 'inv_cancel_001', 'status' => 'EXPIRED'], 200),
        ]);
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function book(): Reservation
    {
        $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN, 'room_type_id' => $this->roomType->id, 'rate_plan_id' => $this->flex->id,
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

    /** The signed cancel address the manage page hands the guest. */
    private function cancelUrl(Reservation $reservation): string
    {
        $url = $this->managePage($reservation)->viewData('page')['props']['cancellation']['url'] ?? null;
        $this->assertIsString($url);

        return $url;
    }

    private function cancel(string $url, bool $confirm = true): TestResponse
    {
        return $this->withSession(['_token' => self::TOKEN])
            ->post($url, ['_token' => self::TOKEN] + ($confirm ? ['confirm' => '1'] : []), ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function bookedCount(): array
    {
        return RoomTypeDailyInventory::withoutGlobalScopes()
            ->where('room_type_id', $this->roomType->id)
            ->whereIn('stay_date', ['2026-12-10', '2026-12-11'])
            ->orderBy('stay_date')
            ->pluck('booked_count')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    private function fees(Reservation $reservation): int
    {
        $folios = Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->pluck('id');

        return (int) FolioEntry::withoutGlobalScopes()->whereIn('folio_id', $folios)->where('entry_type', 'cancellation_fee')->sum('amount_minor');
    }

    public function test_a_guest_cancels_for_free_inside_the_free_window(): void
    {
        $reservation = $this->book();
        $this->assertSame([1, 1], $this->bookedCount());

        $this->managePage($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Public/ManageBooking')
            ->where('cancellation.allowed', true)
            ->where('cancellation.reason', null)
            ->where('cancellation.free', true)
            ->where('cancellation.fee_minor', 0)
            ->where('cancellation.free_until', '2026-12-07')
            ->where('cancellation.paid_minor', 0)
            ->where('cancellation.refund_due_minor', 0)
            ->where('cancellation.owed_minor', 0));

        $response = $this->cancel($this->cancelUrl($reservation));
        $response->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertStringContainsString("/book/{$this->property->code}/manage/{$reservation->confirmation_code}?", (string) $response->headers->get('Location'));

        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->assertSame([0, 0], $this->bookedCount());
        $this->assertSame(0, $this->fees($reservation));

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'reservation.cancelled')->sole();
        $this->assertNull($audit->actor_id);
        $this->assertSame('Cancelled by the guest online', $audit->metadata['reason']);

        Mail::assertSent(DirectBookingCancellationMail::class, fn (DirectBookingCancellationMail $mail): bool => $mail->hasTo('made@guest.test')
            && $mail->reservation->is($reservation)
            && $mail->feeMinor === 0
            && $mail->refundDueMinor === 0);

        // The page now shows the cancellation and offers nothing more.
        $this->get((string) $response->headers->get('Location'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('booking.status', 'cancelled')
                ->where('cancellation.allowed', false)
                ->where('cancellation.reason', 'status')
                ->where('cancellation.url', null));
    }

    public function test_a_late_cancellation_shows_and_posts_the_fee_the_terms_set(): void
    {
        $reservation = $this->book();
        $this->asTenant(function () use ($reservation): void {
            $folio = app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
            app(FolioService::class)->recordPayment($folio, 'edc', 600_000, '2026-12-05');
        });
        $this->property->update(['current_business_date' => '2026-12-09']);

        // One day before arrival: Flexible charges the first night.
        $this->managePage($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cancellation.allowed', true)
            ->where('cancellation.free', false)
            ->where('cancellation.fee_minor', 1_000_000)
            ->where('cancellation.paid_minor', 600_000)
            ->where('cancellation.refund_due_minor', 0)
            ->where('cancellation.owed_minor', 400_000));

        $this->cancel($this->cancelUrl($reservation))->assertSessionHasNoErrors();

        $this->assertSame('cancelled', $reservation->fresh()->status);
        $this->assertSame(1_000_000, $this->fees($reservation));
        Mail::assertSent(DirectBookingCancellationMail::class, fn (DirectBookingCancellationMail $mail): bool => $mail->feeMinor === 1_000_000
            && $mail->refundDueMinor === 0
            && $mail->owedMinor === 400_000);
    }

    public function test_a_paid_deposit_above_the_fee_is_shown_as_due_back(): void
    {
        $reservation = $this->book();
        $this->asTenant(function () use ($reservation): void {
            $folio = app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
            app(FolioService::class)->recordPayment($folio, 'edc', 1_500_000, '2026-12-05');
        });
        $this->property->update(['current_business_date' => '2026-12-09']);

        $this->managePage($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cancellation.fee_minor', 1_000_000)
            ->where('cancellation.refund_due_minor', 500_000)
            ->where('cancellation.owed_minor', 0));

        $this->cancel($this->cancelUrl($reservation))->assertSessionHasNoErrors();
        Mail::assertSent(DirectBookingCancellationMail::class, fn (DirectBookingCancellationMail $mail): bool => $mail->refundDueMinor === 500_000);
    }

    public function test_the_guest_must_confirm_and_the_cancel_address_must_be_signed(): void
    {
        $reservation = $this->book();
        $url = $this->cancelUrl($reservation);

        $this->cancel($url, confirm: false)->assertSessionHasErrors('confirm');
        $this->cancel(strtok($url, '?'))->assertForbidden();
        $this->assertSame('confirmed', $reservation->fresh()->status);
        Mail::assertNotSent(DirectBookingCancellationMail::class);
    }

    public function test_bookings_not_made_here_or_already_started_are_not_cancelled_online(): void
    {
        $reservation = $this->book();
        $url = $this->cancelUrl($reservation);

        // Booked by staff or through an OTA: the guest is sent to the property.
        $reservation->update(['source' => 'booking_com']);
        $this->managePage($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cancellation.allowed', false)
            ->where('cancellation.reason', 'source')
            ->where('cancellation.url', null));
        $this->cancel($url)->assertSessionHasErrors('cancel');
        $this->assertSame('confirmed', $reservation->fresh()->status);

        // Arrival date already passed at the property.
        $reservation->update(['source' => 'booking_engine']);
        $this->property->update(['current_business_date' => '2026-12-11']);
        $this->managePage($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cancellation.allowed', false)
            ->where('cancellation.reason', 'arrived'));
        $this->cancel($url)->assertSessionHasErrors('cancel');

        // Already in house.
        $this->property->update(['current_business_date' => '2026-12-05']);
        $reservation->update(['status' => 'checked_in']);
        $this->managePage($reservation)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('cancellation.allowed', false)
            ->where('cancellation.reason', 'status'));
        $this->cancel($url)->assertSessionHasErrors('cancel');

        $this->assertSame('checked_in', $reservation->fresh()->status);
        $this->assertSame(0, $this->fees($reservation));
        Mail::assertNotSent(DirectBookingCancellationMail::class);
    }
}

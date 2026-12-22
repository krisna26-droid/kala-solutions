<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\FolioReceiptMail;
use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\ReservationRoomRate;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\CashShiftService;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C2.3: check-out. Front desk settles every folio in the flow (cash or EDC), can add a late
 * check-out fee, handles early departures by releasing the unused nights, and sends a receipt.
 */
class CheckOutFlowTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'check-out-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    /** @var array<string, Room> */
    private array $rooms = [];

    private User $frontDesk;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Checkout Co', 'slug' => 'kala-co-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Sanur',
            'code' => 'SNC' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->deluxe = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        foreach (['101', '102'] as $number) {
            $this->rooms[$number] = Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->deluxe->id,
                'room_number' => $number,
            ]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2));

        $this->frontDesk = new User;
        $this->frontDesk->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Front Desk',
            'email' => 'fd.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($this->frontDesk, 'front_desk');
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    /** An in-house stay in room 101 with an optional unpaid charge on the master folio. */
    private function inHouse(string $checkIn = '2026-12-08', string $checkOut = '2026-12-10', int $charge = 0, ?string $email = 'tamu@guest.test', ?Room $room = null): Reservation
    {
        $room ??= $this->rooms['101'];
        $reservation = $this->asTenant(function () use ($checkIn, $checkOut, $charge, $email, $room): Reservation {
            $guest = Guest::create(array_filter(['tenant_id' => $this->tenant->id, 'first_name' => 'Ketut', 'last_name' => 'Sari', 'email' => $email]));
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                [['room_type_id' => $room->room_type_id, 'room_id' => $room->id]],
            );
            $folio = app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
            if ($charge > 0) {
                app(FolioService::class)->postAddonCharge($folio, 'Room charges', $charge, '2026-12-09', false);
            }

            return $reservation;
        });
        $reservation->forceFill(['status' => 'checked_in'])->save();

        return $reservation->fresh();
    }

    private function masterFolio(Reservation $reservation): Folio
    {
        return Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->whereNull('reservation_room_id')->orderBy('id')->firstOrFail();
    }

    /** Folio balances go through tenant-scoped entries, so read them inside the tenant context. */
    private function balance(Folio $folio): int
    {
        return $this->asTenant(fn (): int => $folio->fresh()->balanceMinor());
    }

    private function submit(string $uri, array $payload = [], string $locale = 'id')
    {
        return $this->actingAs($this->frontDesk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => $locale])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function booked(string $date): int
    {
        return (int) RoomTypeDailyInventory::withoutGlobalScopes()->where('room_type_id', $this->deluxe->id)->where('stay_date', $date)->value('booked_count');
    }

    public function test_check_out_page_lists_every_folio_with_its_balance(): void
    {
        $this->withoutVite();
        $reservation = $this->inHouse(charge: 2_000_000);

        $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}/check-out")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('FrontDesk/CheckOut')
                ->where('reservation.confirmation_code', $reservation->confirmation_code)
                ->where('early_departure', false)
                ->has('folios', 1)
                ->where('folios.0.balance_minor', 2_000_000)
                ->where('balance_minor', 2_000_000)
                ->where('cash_shift_open', false)
                ->where('guest.email', 'tamu@guest.test'));
    }

    public function test_front_desk_settles_the_folio_by_edc_and_checks_out(): void
    {
        $reservation = $this->inHouse(charge: 2_000_000);
        $folio = $this->masterFolio($reservation);

        $this->submit("/reservations/{$reservation->id}/check-out/payments", [
            'folio_id' => $folio->id,
            'method' => 'edc',
            'amount_minor' => 2_000_000,
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, $this->balance($folio));

        $this->submit("/reservations/{$reservation->id}/check-out")->assertSessionHasNoErrors();
        $this->assertSame('checked_out', $reservation->fresh()->status);
    }

    public function test_cash_needs_an_open_shift_and_payments_cannot_overpay(): void
    {
        $reservation = $this->inHouse(charge: 500_000);
        $folio = $this->masterFolio($reservation);

        $this->submit("/reservations/{$reservation->id}/check-out/payments", [
            'folio_id' => $folio->id, 'method' => 'cash', 'amount_minor' => 500_000,
        ])->assertSessionHasErrors('payment');

        $this->submit("/reservations/{$reservation->id}/check-out/payments", [
            'folio_id' => $folio->id, 'method' => 'edc', 'amount_minor' => 600_000,
        ])->assertSessionHasErrors('amount_minor');

        $this->asTenant(fn () => app(CashShiftService::class)->openShift($this->property->fresh(), $this->frontDesk->id, 100_000));

        $this->submit("/reservations/{$reservation->id}/check-out/payments", [
            'folio_id' => $folio->id, 'method' => 'cash', 'amount_minor' => 500_000,
        ])->assertSessionHasNoErrors();

        $this->assertSame(0, $this->balance($folio));
        $this->assertSame(1, FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->where('entry_type', 'payment_cash')->count());
    }

    public function test_payments_only_go_to_this_reservations_folios(): void
    {
        $reservation = $this->inHouse(charge: 500_000);
        $other = $this->inHouse('2026-12-08', '2026-12-10', 500_000, null, $this->rooms['102']);

        $this->submit("/reservations/{$reservation->id}/check-out/payments", [
            'folio_id' => $this->masterFolio($other)->id, 'method' => 'edc', 'amount_minor' => 500_000,
        ])->assertNotFound();

        $this->assertSame(500_000, $this->balance($this->masterFolio($other)));
    }

    public function test_late_check_out_fee_goes_to_the_master_folio(): void
    {
        $reservation = $this->inHouse();

        $this->submit("/reservations/{$reservation->id}/check-out/late-fee", ['amount_minor' => 250_000])
            ->assertSessionHasNoErrors();

        $fee = FolioEntry::withoutGlobalScopes()->where('folio_id', $this->masterFolio($reservation)->id)->where('description', 'like', 'Late check-out%')->first();
        $this->assertNotNull($fee);
        $this->assertSame(250_000, (int) $fee->amount_minor);
        $this->assertNotNull(AuditLog::withoutGlobalScopes()->where('action', 'reservation.late_check_out_fee')->where('auditable_id', $reservation->id)->first());
    }

    public function test_early_departure_must_be_confirmed_and_releases_the_unused_nights(): void
    {
        $reservation = $this->inHouse('2026-12-08', '2026-12-12');
        $stay = ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->firstOrFail();

        $this->submit("/reservations/{$reservation->id}/check-out")->assertSessionHasErrors('status');
        $this->assertSame('checked_in', $reservation->fresh()->status);

        $this->submit("/reservations/{$reservation->id}/check-out", ['early_departure' => true])->assertSessionHasNoErrors();

        $fresh = $reservation->fresh();
        $this->assertSame('checked_out', $fresh->status);
        $this->assertSame('2026-12-10', $fresh->check_out_date->toDateString());
        $this->assertSame(0, $this->booked('2026-12-10'));
        $this->assertSame(0, $this->booked('2026-12-11'));
        $this->assertSame(1, $this->booked('2026-12-09'));
        $this->assertSame(0, RoomNight::withoutGlobalScopes()->where('reservation_room_id', $stay->id)->where('stay_date', '>=', '2026-12-10')->count());
        $this->assertSame(['2026-12-08', '2026-12-09'], ReservationRoomRate::withoutGlobalScopes()
            ->where('reservation_room_id', $stay->id)->orderBy('stay_date')->get()->map(fn ($r) => $r->stay_date->toDateString())->all());
        $this->assertSame(2_000_000, (int) $fresh->estimated_total_minor);

        $log = AuditLog::withoutGlobalScopes()->where('action', 'reservation.checked_out')->where('auditable_id', $reservation->id)->firstOrFail();
        $this->assertTrue($log->metadata['early_departure']);
        $this->assertSame('2026-12-12', $log->metadata['booked_check_out_date']);
    }

    public function test_a_guest_who_arrived_today_cannot_take_early_departure_here(): void
    {
        $reservation = $this->inHouse('2026-12-10', '2026-12-12');

        $this->submit("/reservations/{$reservation->id}/check-out", ['early_departure' => true])->assertSessionHasErrors('status');

        $this->assertSame('checked_in', $reservation->fresh()->status);
    }

    public function test_receipt_is_emailed_on_request_and_viewable_by_the_front_desk(): void
    {
        $reservation = $this->inHouse();
        $folio = $this->masterFolio($reservation);

        $this->submit("/reservations/{$reservation->id}/check-out", ['email_receipt' => true])->assertSessionHasNoErrors();

        Mail::assertSent(FolioReceiptMail::class, fn (FolioReceiptMail $mail): bool => $mail->hasTo('tamu@guest.test') && $mail->folio->is($folio));

        $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}/folios/{$folio->id}/receipt")
            ->assertOk()
            ->assertSee($folio->folio_number);

        $other = $this->inHouse('2026-12-08', '2026-12-10', 0, null, $this->rooms['102']);
        $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}/folios/{$this->masterFolio($other)->id}/receipt")
            ->assertNotFound();
    }

    public function test_no_receipt_is_sent_when_the_guest_has_no_email(): void
    {
        $reservation = $this->inHouse(email: null);

        $this->submit("/reservations/{$reservation->id}/check-out", ['email_receipt' => true])->assertSessionHasNoErrors();

        $this->assertSame('checked_out', $reservation->fresh()->status);
        Mail::assertNothingSent();
    }

    public function test_check_out_does_not_claim_a_receipt_was_emailed_when_mail_only_goes_to_the_log(): void
    {
        config(['mail.default' => 'log']);
        $reservation = $this->inHouse();

        $response = $this->submit("/reservations/{$reservation->id}/check-out", ['email_receipt' => true])->assertSessionHasNoErrors();

        $this->assertSame('checked_out', $reservation->fresh()->status);
        $message = (string) $response->getSession()->get('success');
        $this->assertStringNotContainsString('Kuitansi dikirim', $message);
        $this->assertStringContainsString('belum terkirim', $message);
    }

    public function test_messages_follow_the_language_the_staff_picked(): void
    {
        $english = $this->inHouse(charge: 1_000_000);
        $folio = $this->masterFolio($english);

        $paid = $this->submit("/reservations/{$english->id}/check-out/payments", ['folio_id' => $folio->id, 'method' => 'edc', 'amount_minor' => 1_000_000], 'en');
        $this->assertSame('Payment recorded on the folio.', $paid->getSession()->get('success'));

        $out = $this->submit("/reservations/{$english->id}/check-out", ['email_receipt' => true], 'en');
        $this->assertSame("Checked out {$english->confirmation_code}. Receipt emailed to the guest.", $out->getSession()->get('success'));

        $indonesian = $this->inHouse(room: $this->rooms['102']);
        $out = $this->submit("/reservations/{$indonesian->id}/check-out", ['email_receipt' => true], 'id');
        $this->assertSame("Check-out {$indonesian->confirmation_code} selesai. Kuitansi dikirim ke email tamu.", $out->getSession()->get('success'));
    }

    public function test_refusals_follow_the_language_the_staff_picked(): void
    {
        $reservation = $this->inHouse('2026-12-08', '2026-12-12', charge: 500_000);
        $folio = $this->masterFolio($reservation);

        $this->submit("/reservations/{$reservation->id}/check-out/payments", ['folio_id' => $folio->id, 'method' => 'cash', 'amount_minor' => 500_000], 'en')
            ->assertSessionHasErrors(['payment' => 'A cash payment needs an open cash shift. Open one in Cash Shift & Audit.']);
        $this->submit("/reservations/{$reservation->id}/check-out/payments", ['folio_id' => $folio->id, 'method' => 'edc', 'amount_minor' => 600_000], 'en')
            ->assertSessionHasErrors(['amount_minor' => 'The amount is more than the folio balance. Overpayments are not recorded here.']);
        $this->submit("/reservations/{$reservation->id}/check-out", [], 'en')
            ->assertSessionHasErrors(['status' => 'The guest is booked to check out on 2026-12-12. Confirm the early departure to release the remaining nights.']);

        $this->submit("/reservations/{$reservation->id}/check-out", [], 'id')
            ->assertSessionHasErrors(['status' => 'Tamu dijadwalkan check-out 2026-12-12. Konfirmasi early check-out untuk melepas malam yang tersisa.']);
    }
}

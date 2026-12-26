<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\NightAuditRun;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\AutoNightAudit;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * What a stay owes is only known once its nights are posted. So the day is not closed while a
 * guest due to leave is still in house (their room would look free and could be sold again), a
 * credit is handed back only once the stay is over, and an invoice issued before then says that
 * nights are still to come.
 */
class StayEndRulesTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    /** @var array<string, Room> */
    private array $rooms = [];

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Stay End', 'slug' => 'kala-end-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Stay End',
            'code' => 'KSE' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'current_business_date' => '2026-12-10',
            'night_audit_hour' => 2,
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'GDN', 'name' => 'Garden', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
        ]);
        foreach (['101', '102'] as $number) {
            $this->rooms[$number] = Room::create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->type->id, 'room_number' => $number]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function as(string $role): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    /** A stay in room 101 (checked in unless said otherwise) with what is already paid on its folio. */
    private function stay(string $checkIn, string $checkOut, int $paid = 0, string $status = 'checked_in', string $room = '101'): Reservation
    {
        $reservation = $this->asTenant(function () use ($checkIn, $checkOut, $paid, $room): Reservation {
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property,
                Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Ketut', 'last_name' => 'Sari']),
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                [['room_type_id' => $this->type->id, 'room_id' => $this->rooms[$room]->id]],
            );
            if ($paid > 0) {
                app(FolioService::class)->recordPayment(app(FolioService::class)->getOrCreatePrimaryFolio($reservation), 'edc', $paid, $checkIn);
            }

            return $reservation;
        });
        $reservation->forceFill(['status' => $status])->save();

        return $reservation->fresh();
    }

    private function folioOf(Reservation $reservation): Folio
    {
        return Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->orderBy('id')->firstOrFail();
    }

    private function closeDay(string $role = 'owner')
    {
        return $this->as($role)->post('/night-audit/run', ['business_date' => $this->property->fresh()->current_business_date->toDateString()]);
    }

    public function test_the_day_is_not_closed_while_a_guest_due_to_leave_is_still_in_house(): void
    {
        $this->withoutVite();
        $leaving = $this->stay('2026-12-08', '2026-12-10');
        $staying = $this->stay('2026-12-09', '2026-12-12', room: '102');

        $this->as('owner')->get('/cash-audit')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('pendingDepartures', 1)
                ->where('pendingDepartures.0.id', $leaving->id)
                ->where('pendingDepartures.0.confirmation_code', $leaving->confirmation_code));

        $this->closeDay()->assertSessionHas('error', fn (string $message) => str_contains($message, $leaving->confirmation_code)
            && ! str_contains($message, $staying->confirmation_code));
        $this->assertSame(0, NightAuditRun::withoutGlobalScopes()->count());
        $this->assertSame('2026-12-10', $this->property->fresh()->current_business_date->toDateString());

        // Once the guest has checked out the day closes as usual.
        $leaving->forceFill(['status' => 'checked_out'])->save();
        $this->closeDay()->assertSessionHas('success');
        $this->assertSame('2026-12-11', $this->property->fresh()->current_business_date->toDateString());
    }

    public function test_the_automatic_night_audit_leaves_such_a_day_to_staff(): void
    {
        $this->stay('2026-12-08', '2026-12-10');
        $this->property->forceFill(['auto_night_audit' => true])->save();
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-11 03:00', 'Asia/Makassar'));

        $results = app(AutoNightAudit::class)->run();

        $this->assertSame('departures_pending', collect($results)->firstWhere('property', $this->property->code)['result']);
        $this->assertSame(0, NightAuditRun::withoutGlobalScopes()->count());
    }

    public function test_a_credit_is_handed_back_only_once_the_stay_is_over(): void
    {
        $this->withoutVite();
        // Paid 3,000,000 for three nights, none posted yet: the "credit" is the stay still to come.
        $inHouse = $this->stay('2026-12-10', '2026-12-13', paid: 3_000_000);
        $folio = $this->folioOf($inHouse);

        $this->as('owner')->get("/folios/{$folio->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('folio.credit_minor', 3_000_000)->where('folio.stay_charges_complete', false));
        $this->as('owner')->post("/folios/{$folio->id}/refunds", ['method' => 'edc', 'amount_minor' => 3_000_000, 'note' => 'Refund'])
            ->assertSessionHas('error', 'A credit is handed back once the stay is over (checked out, cancelled or no-show).');
        $this->assertSame(0, FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->where('entry_type', 'like', 'refund_%')->count());

        // A cancelled booking is over: its credit can go back.
        $cancelled = $this->stay('2026-12-15', '2026-12-16', paid: 500_000, status: 'cancelled', room: '102');
        $cancelledFolio = $this->folioOf($cancelled);
        $this->as('owner')->get("/folios/{$cancelledFolio->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('folio.stay_charges_complete', true));
        $this->as('owner')->post("/folios/{$cancelledFolio->id}/refunds", ['method' => 'edc', 'amount_minor' => 500_000, 'note' => 'Cancelled'])
            ->assertSessionHas('success');

        // So is a stay on its departure day, once every night is on the folio.
        $this->property->forceFill(['current_business_date' => '2026-12-13'])->save();
        $this->as('owner')->get("/folios/{$folio->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('folio.stay_charges_complete', true));
    }

    public function test_an_early_departure_with_a_credit_is_shortened_so_the_credit_can_be_handed_back(): void
    {
        // Three nights paid ahead, one posted, leaving today instead of in two days.
        $reservation = $this->stay('2026-12-09', '2026-12-12', paid: 3_000_000);
        $folio = $this->folioOf($reservation);
        $this->asTenant(fn () => app(FolioService::class)->postAddonCharge($folio, 'Room 9 Dec', 1_000_000, '2026-12-09', false));

        $this->as('front_desk')->post("/reservations/{$reservation->id}/check-out", ['early_departure' => true])
            ->assertSessionHasErrors('status');
        // The stay was shortened first, so what is left is the real credit for the unused nights.
        $this->assertStringContainsString('2000000', (string) session('errors')->first('status'));
        $fresh = $reservation->fresh();
        $this->assertSame(['checked_in', '2026-12-10'], [$fresh->status, $fresh->check_out_date->toDateString()]);

        // The stay now ends today, so finance hands the credit back and the guest leaves.
        $this->as('finance')->post("/folios/{$folio->id}/refunds", ['method' => 'edc', 'amount_minor' => 2_000_000, 'note' => 'Unused nights'])
            ->assertSessionHas('success');
        $this->as('front_desk')->post("/reservations/{$reservation->id}/check-out")->assertSessionHasNoErrors();
        $this->assertSame('checked_out', $reservation->fresh()->status);
    }

    public function test_an_invoice_issued_before_every_night_is_posted_says_so(): void
    {
        $this->withoutVite();
        $reservation = $this->stay('2026-12-10', '2026-12-12', paid: 500_000);
        $folio = $this->folioOf($reservation);

        $this->as('finance')->get("/folios/{$folio->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('folio.stay_charges_complete', false)->where('folio.nights_to_post', 2));

        // Still allowed: a guest may ask for one mid-stay.
        $this->as('finance')->post("/folios/{$folio->id}/invoices", ['bill_to' => 'guest'])->assertSessionHasNoErrors();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Allotment;
use App\Models\AuditLog;
use App\Models\ChannelConnection;
use App\Models\ChannelRoomMapping;
use App\Models\Guest;
use App\Models\Property;
use App\Models\RatePlan;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\AllotmentHolds;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Channels\ChannelManagerService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Allotments: rooms of one type held for a wholesaler, agent or company over a date range. Held rooms
 * are kept from general sale (staff, booking engine, channels) until each night's release date, the
 * contract holder's bookings pick them up, and the page shows pickup against the contract.
 */
class AllotmentTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    private ChannelConnection $connection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Allot', 'slug' => 'kala-allot-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala ALT',
            'code' => 'ALT' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-10',
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'DLX', 'name' => 'Deluxe', 'max_occupancy' => 2, 'base_rate_minor' => 1_000_000,
        ]);
        foreach (['A1', 'A2', 'A3', 'A4'] as $number) {
            Room::create([
                'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
                'room_type_id' => $this->type->id, 'room_number' => $number,
            ]);
        }
        $plan = RatePlan::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->type->id,
            'code' => 'BAR', 'name' => 'Best available', 'meal_plan' => 'RO', 'base_rate_minor' => 1_000_000,
            'base_occupancy' => 2, 'extra_person_rate_minor' => 0, 'is_active' => true,
        ]);
        $this->connection = ChannelConnection::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'channel_code' => 'agoda', 'name' => 'Agoda', 'is_active' => true,
        ]);
        ChannelRoomMapping::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'channel_connection_id' => $this->connection->id,
            'room_type_id' => $this->type->id, 'rate_plan_id' => $plan->id,
            'external_room_id' => 'AG-DLX', 'external_rate_id' => 'AG-BAR', 'is_active' => true,
        ]);
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function signedIn(string $role): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    /** Nights 20, 21 and 22 December, three rooms, released seven days before each night. */
    private function allotment(array $overrides = []): Allotment
    {
        return $this->asTenant(fn () => Allotment::create($overrides + [
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'WTB',
            'name' => 'Bali Wholesale',
            'room_type_id' => $this->type->id,
            'start_date' => '2026-12-20',
            'end_date' => '2026-12-22',
            'rooms' => 3,
            'release_days' => 7,
            'is_active' => true,
        ]));
    }

    private function staffBooking(string $in, string $out, ?Allotment $allotment = null)
    {
        return $this->signedIn('front_desk')->post('/reservations', array_filter([
            'first_name' => 'Made',
            'last_name' => Str::random(5),
            'lines' => [['room_type_id' => $this->type->id, 'quantity' => 1]],
            'check_in_date' => $in,
            'check_out_date' => $out,
            'allotment_id' => $allotment?->id,
        ], fn ($value) => $value !== null));
    }

    private function businessDate(string $date): void
    {
        $this->property->forceFill(['current_business_date' => $date])->save();
    }

    /** @return array<string, int> */
    private function held(array $dates): array
    {
        return $this->asTenant(fn () => app(AllotmentHolds::class)->heldByNight($this->property, $this->type->id, $dates));
    }

    public function test_rate_managers_create_allotments_that_must_fit_the_free_rooms(): void
    {
        $this->signedIn('manager')->post('/allotments', [
            'code' => ' wtb ', 'name' => 'Bali Wholesale', 'room_type_id' => $this->type->id,
            'start_date' => '2026-12-20', 'end_date' => '2026-12-22', 'rooms' => 3, 'release_days' => 7, 'notes' => 'Contract 2027',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $allotment = Allotment::withoutGlobalScopes()->sole();
        $this->assertSame('WTB', $allotment->code);
        $this->assertSame(3, $allotment->rooms);
        $this->assertSame('2026-12-22', $allotment->end_date->toDateString());
        $this->assertTrue($allotment->is_active);
        $this->assertNotNull(AuditLog::withoutGlobalScopes()->where('action', 'allotment.created')->first());

        // Two rooms are already sold on the 25th: a block of three cannot be held there.
        $this->staffBooking('2026-12-25', '2026-12-26')->assertSessionHasNoErrors();
        $this->staffBooking('2026-12-25', '2026-12-26')->assertSessionHasNoErrors();
        $this->signedIn('manager')->post('/allotments', [
            'code' => 'XMAS', 'name' => 'Agent', 'room_type_id' => $this->type->id,
            'start_date' => '2026-12-24', 'end_date' => '2026-12-25', 'rooms' => 3, 'release_days' => 3,
        ])->assertSessionHasErrors(['rooms' => 'Not enough free rooms on 2026-12-25: only 2 left of this type.']);

        // Nor can it overlap another block beyond what is left.
        $this->signedIn('manager')->post('/allotments', [
            'code' => 'AGT', 'name' => 'Agent', 'room_type_id' => $this->type->id,
            'start_date' => '2026-12-21', 'end_date' => '2026-12-21', 'rooms' => 2, 'release_days' => 0,
        ])->assertSessionHasErrors(['rooms' => 'Not enough free rooms on 2026-12-21: only 1 left of this type.']);

        $this->signedIn('manager')->post('/allotments', [
            'code' => 'WTB', 'name' => 'Again', 'room_type_id' => $this->type->id,
            'start_date' => '2027-01-05', 'end_date' => '2027-01-06', 'rooms' => 1, 'release_days' => 0,
        ])->assertSessionHasErrors('code');
        $this->signedIn('manager')->post('/allotments', [
            'code' => 'BAD', 'name' => 'Backwards', 'room_type_id' => $this->type->id,
            'start_date' => '2027-01-06', 'end_date' => '2027-01-05', 'rooms' => 1, 'release_days' => 0,
        ])->assertSessionHasErrors('end_date');
        $this->signedIn('manager')->post('/allotments', [
            'code' => 'FAR', 'name' => 'Beyond the horizon', 'room_type_id' => $this->type->id,
            'start_date' => '2028-06-01', 'end_date' => '2028-06-02', 'rooms' => 1, 'release_days' => 0,
        ])->assertSessionHasErrors('start_date');
        $this->assertSame(1, Allotment::withoutGlobalScopes()->count());

        $this->signedIn('front_desk')->get('/allotments')->assertForbidden();
        $this->signedIn('front_desk')->post('/allotments', ['code' => 'X'])->assertForbidden();
    }

    public function test_held_rooms_stay_off_general_sale_until_released_and_the_holder_picks_them_up(): void
    {
        $allotment = $this->allotment();

        // Four rooms, three held: one left for everyone else on the 20th.
        $this->staffBooking('2026-12-20', '2026-12-21')->assertSessionHasNoErrors();
        $this->staffBooking('2026-12-20', '2026-12-21')->assertSessionHasErrors('booking');

        // The holder's bookings use the held rooms.
        foreach (range(1, 3) as $i) {
            $this->staffBooking('2026-12-20', '2026-12-21', $allotment)->assertSessionHasNoErrors();
        }
        $this->assertSame(3, Reservation::withoutGlobalScopes()->where('allotment_id', $allotment->id)->count());
        $this->assertSame(['2026-12-20' => 0, '2026-12-21' => 3, '2026-12-22' => 3], $this->held(['2026-12-20', '2026-12-21', '2026-12-22']));

        // A booking for the holder must fit the contract: its room type and its nights.
        $this->staffBooking('2026-12-22', '2026-12-24', $allotment)->assertSessionHasErrors('allotment_id');

        $picked = Reservation::withoutGlobalScopes()->where('allotment_id', $allotment->id)->first();
        $this->withoutVite();
        $this->signedIn('front_desk')->get("/reservations/{$picked->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('reservation.allotment.code', 'WTB')
                ->where('reservation.allotment.name', 'Bali Wholesale'));

        // Seven days before the 21st the hold on that night is released; the 22nd is still held.
        $this->businessDate('2026-12-14');
        $this->assertSame(['2026-12-21' => 0, '2026-12-22' => 3], $this->held(['2026-12-21', '2026-12-22']));
        foreach (range(1, 4) as $i) {
            $this->staffBooking('2026-12-21', '2026-12-22')->assertSessionHasNoErrors();
        }
        $this->staffBooking('2026-12-22', '2026-12-23')->assertSessionHasNoErrors();
        $this->staffBooking('2026-12-22', '2026-12-23')->assertSessionHasErrors('booking');
    }

    public function test_the_page_shows_pickup_against_the_contract_night_by_night(): void
    {
        $allotment = $this->allotment();
        $this->allotment(['code' => 'OLD', 'name' => 'Old contract', 'start_date' => '2027-01-10', 'end_date' => '2027-01-10', 'rooms' => 1, 'is_active' => false]);
        $this->staffBooking('2026-12-20', '2026-12-22', $allotment)->assertSessionHasNoErrors();
        $this->staffBooking('2026-12-20', '2026-12-21', $allotment)->assertSessionHasNoErrors();

        $this->withoutVite();
        $this->signedIn('finance')->get('/allotments')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Allotments/Index')
                ->has('roomTypes', 1)
                ->has('allotments', 2)
                ->where('allotments.0.code', 'WTB')
                ->where('allotments.0.room_type_name', 'Deluxe')
                ->where('allotments.0.contracted_room_nights', 9)
                ->where('allotments.0.picked_up_room_nights', 3)
                ->where('allotments.0.held_room_nights', 6)
                ->where('allotments.0.released_room_nights', 0)
                ->where('allotments.0.pickup_pct', 33.3)
                ->where('allotments.0.next_release_date', '2026-12-13')
                ->where('allotments.1.code', 'OLD')
                ->where('allotments.1.is_active', false)
                ->where('allotments.1.held_room_nights', 0));

        $this->businessDate('2026-12-14');
        $this->signedIn('manager')->get("/allotments/{$allotment->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Allotments/Show')
                ->where('allotment.code', 'WTB')
                ->has('nights', 3)
                ->where('nights.0.date', '2026-12-20')
                ->where('nights.0.picked_up', 2)
                ->where('nights.0.held', 0)
                ->where('nights.0.released', 1)
                ->where('nights.0.release_date', '2026-12-13')
                ->where('nights.1.date', '2026-12-21')
                ->where('nights.1.picked_up', 1)
                ->where('nights.1.released', 2)
                ->where('nights.2.date', '2026-12-22')
                ->where('nights.2.picked_up', 0)
                ->where('nights.2.held', 3)
                ->where('nights.2.released', 0)
                ->has('reservations', 2));
    }

    public function test_edits_must_still_fit_and_switching_off_frees_the_rooms(): void
    {
        $allotment = $this->allotment();
        $this->staffBooking('2026-12-21', '2026-12-22')->assertSessionHasNoErrors();
        $fields = ['name' => 'Bali Wholesale Co', 'start_date' => '2026-12-20', 'end_date' => '2026-12-22', 'release_days' => 5];

        $this->signedIn('manager')->post("/allotments/{$allotment->id}", $fields + ['rooms' => 4])
            ->assertSessionHasErrors(['rooms' => 'Not enough free rooms on 2026-12-21: only 3 left of this type.']);
        $this->signedIn('manager')->post("/allotments/{$allotment->id}", $fields + ['rooms' => 2, 'code' => 'HACK', 'room_type_id' => 999])
            ->assertSessionHasNoErrors();
        $fresh = $allotment->fresh();
        $this->assertSame(['WTB', 'Bali Wholesale Co', 2, 5], [$fresh->code, $fresh->name, $fresh->rooms, $fresh->release_days]);
        // assertEquals: the JSON column does not keep key order.
        $this->assertEquals(['rooms' => 3, 'release_days' => 7, 'name' => 'Bali Wholesale'],
            array_intersect_key(AuditLog::withoutGlobalScopes()->where('action', 'allotment.updated')->sole()->metadata['before'], ['rooms' => 1, 'release_days' => 1, 'name' => 1]));

        $this->signedIn('manager')->post("/allotments/{$allotment->id}/toggle")->assertSessionHasNoErrors();
        $this->assertFalse($allotment->fresh()->is_active);
        $this->assertSame(['2026-12-20' => 0], $this->held(['2026-12-20']));
        foreach (range(1, 4) as $i) {
            $this->staffBooking('2026-12-20', '2026-12-21')->assertSessionHasNoErrors();
        }
        // A switched-off contract takes no bookings.
        $this->staffBooking('2026-12-22', '2026-12-23', $allotment)->assertSessionHasErrors('allotment_id');

        // Switching it back on must fit again: the 20th is now full.
        $this->signedIn('manager')->post("/allotments/{$allotment->id}/toggle")
            ->assertSessionHasErrors(['rooms' => 'Not enough free rooms on 2026-12-20: only 0 left of this type.']);
        $this->assertFalse($allotment->fresh()->is_active);

        $other = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'other-' . Str::random(4), 'status' => 'active']);
        $this->signedIn('manager')->post('/allotments', [
            'code' => 'OTH', 'name' => 'Other type', 'room_type_id' => RoomType::create([
                'tenant_id' => $other->id, 'property_id' => Property::create(['tenant_id' => $other->id, 'name' => 'Other', 'code' => 'OTH' . Str::random(3), 'current_business_date' => '2026-12-10'])->id,
                'code' => 'STD', 'name' => 'Standard', 'max_occupancy' => 2, 'base_rate_minor' => 1,
            ])->id,
            'start_date' => '2027-01-05', 'end_date' => '2027-01-06', 'rooms' => 1, 'release_days' => 0,
        ])->assertSessionHasErrors('room_type_id');
    }

    public function test_channels_and_the_booking_engine_see_held_rooms_as_sold_but_ota_bookings_are_still_taken(): void
    {
        $this->allotment();

        $updates = collect($this->asTenant(fn () => app(ChannelManagerService::class)
            ->buildAriPayload($this->property, $this->connection, '2026-12-19', 3)))->keyBy('stay_date');
        $this->assertSame(4, $updates['2026-12-19']['available_units']);
        $this->assertSame(1, $updates['2026-12-20']['available_units']);
        $this->assertSame(1, $updates['2026-12-21']['available_units']);

        $this->withoutVite();
        $this->get("/book/{$this->property->code}?check_in=2026-12-20&check_out=2026-12-21&adults=2")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('offers.0.available_units', 1));

        $this->staffBooking('2026-12-20', '2026-12-21')->assertSessionHasNoErrors();

        // The channel already sold it (for example before the hold reached it): the room is free, so take the booking.
        $result = app(ChannelManagerService::class)->ingestReservation($this->property, $this->connection, [
            'external_booking_id' => 'AG-1001', 'external_room_id' => 'AG-DLX', 'external_rate_id' => 'AG-BAR',
            'check_in' => '2026-12-20', 'check_out' => '2026-12-21', 'adults' => 2, 'currency' => 'IDR', 'total_minor' => 1_000_000,
            'guest' => ['first_name' => 'Chloe', 'last_name' => 'Bennett', 'email' => 'chloe@example.com', 'nationality_code' => 'AU'],
        ]);
        $this->assertSame('ingested', $result['status']);

        // Holds stay in force for everyone else afterwards.
        $this->expectException(\App\Exceptions\BookingConflictException::class);
        $this->asTenant(fn () => app(ReservationBookingService::class)->createReservation(
            $this->property,
            Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Late', 'last_name' => 'Guest']),
            CarbonImmutable::parse('2026-12-20'),
            CarbonImmutable::parse('2026-12-21'),
            [['room_type_id' => $this->type->id]],
        ));
    }
}

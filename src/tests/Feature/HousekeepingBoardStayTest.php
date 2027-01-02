<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Housekeeping cleans in the order the stays need: a room a guest leaves today before one still
 * occupied, and a room someone arrives in today first of all. The board says, per room, whether it
 * is occupied, due to be vacated, or expecting a guest on the business date.
 */
class HousekeepingBoardStayTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala HK Stay', 'slug' => 'kala-hks-' . Str::random(4)]);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Stay',
            'code' => 'HKS-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
    }

    private function room(string $number): Room
    {
        return Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->type->id,
            'room_number' => $number,
            'housekeeping_status' => 'dirty',
        ]);
    }

    private function stay(Room $room, string $status, string $in, string $out, string $lineStatus = 'active'): void
    {
        $this->sequence++;
        $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Guest', 'last_name' => 'No' . $this->sequence]);
        $reservation = Reservation::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'confirmation_code' => sprintf('HKS-%04d', $this->sequence),
            'primary_guest_id' => $guest->id,
            'status' => $status,
            'check_in_date' => $in,
            'check_out_date' => $out,
            'currency_code' => 'IDR',
            'estimated_total_minor' => 1_000_000,
            'source' => 'direct',
        ]);
        ReservationRoom::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'reservation_id' => $reservation->id,
            'room_type_id' => $this->type->id,
            'room_id' => $room->id,
            'check_in_date' => $in,
            'check_out_date' => $out,
            'status' => $lineStatus,
        ]);
    }

    public function test_each_room_says_whether_it_is_occupied_vacated_or_expected_today(): void
    {
        $occupied = $this->room('101');
        $this->stay($occupied, 'checked_in', '2026-12-09', '2026-12-12');

        $departing = $this->room('102');
        $this->stay($departing, 'checked_in', '2026-12-08', '2026-12-10');

        $arriving = $this->room('103');
        $this->stay($arriving, 'confirmed', '2026-12-10', '2026-12-12');

        // Out this morning, the next guest in this afternoon.
        $turnover = $this->room('104');
        $this->stay($turnover, 'checked_in', '2026-12-08', '2026-12-10');
        $this->stay($turnover, 'confirmed', '2026-12-10', '2026-12-11');

        // Cancelled, later, already left or a released line: none of it is today's work.
        $vacant = $this->room('105');
        $this->stay($vacant, 'cancelled', '2026-12-10', '2026-12-12');
        $this->stay($vacant, 'confirmed', '2026-12-12', '2026-12-14');
        $this->stay($vacant, 'checked_out', '2026-12-08', '2026-12-10');
        $this->stay($vacant, 'confirmed', '2026-12-10', '2026-12-12', 'cancelled');

        // Due yesterday and not here yet: still expected until the night audit calls it a no-show.
        $late = $this->room('106');
        $this->stay($late, 'confirmed', '2026-12-09', '2026-12-12');

        $desk = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'front_desk');

        $this->actingAs($desk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/housekeeping')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Housekeeping/Index')
                ->where('rooms.0.room_number', '101')
                ->where('rooms.0.stay', ['occupancy' => 'occupied', 'arriving' => false])
                ->where('rooms.1.stay', ['occupancy' => 'departing', 'arriving' => false])
                ->where('rooms.2.stay', ['occupancy' => 'vacant', 'arriving' => true])
                ->where('rooms.3.stay', ['occupancy' => 'departing', 'arriving' => true])
                ->where('rooms.4.stay', ['occupancy' => 'vacant', 'arriving' => false])
                ->where('rooms.5.stay', ['occupancy' => 'vacant', 'arriving' => true]));
    }

    public function test_the_board_reads_stays_of_its_own_property_only(): void
    {
        $here = $this->room('101');
        $other = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Other',
            'code' => 'HKO-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->stay($here, 'checked_in', '2026-12-09', '2026-12-12');

        $desk = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'front_desk');

        $this->actingAs($desk)
            ->withSession(['active_property_id' => $other->id])
            ->get('/housekeeping')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rooms', 0));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DailyRate;
use App\Models\Property;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomNight;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

class InteractiveTapeChartTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    public function test_staff_can_quick_book_and_drag_move_on_interactive_tape_chart(): void
    {
        $tenant = Tenant::create(['name' => 'Kala Tape', 'slug' => 'kala-tape']);
        $property = Property::create([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Ubud',
            'code' => 'KUB',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-04',
        ]);
        $rt = RoomType::create([
            'tenant_id' => $tenant->id,
            'property_id' => $property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1500000,
        ]);
        $room1 = Room::create(['tenant_id' => $tenant->id, 'property_id' => $property->id, 'room_type_id' => $rt->id, 'room_number' => '101']);
        $room2 = Room::create(['tenant_id' => $tenant->id, 'property_id' => $property->id, 'room_type_id' => $rt->id, 'room_number' => '102']);
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $tenant->id]));

        foreach (['2026-12-04', '2026-12-05', '2026-12-06'] as $date) {
            RoomTypeDailyInventory::create([
                'tenant_id' => $tenant->id,
                'property_id' => $property->id,
                'room_type_id' => $rt->id,
                'stay_date' => $date,
                'total_rooms' => 2,
                'ooo_rooms' => 0,
                'booked_count' => 0,
            ]);
            DailyRate::create([
                'tenant_id' => $tenant->id,
                'property_id' => $property->id,
                'room_type_id' => $rt->id,
                'stay_date' => $date,
                'rate_minor' => 1500000,
                'currency_code' => 'IDR',
            ]);
        }

        $token = 'kala-tc-token';
        $headers = ['X-CSRF-TOKEN' => $token];

        $this->actingAs($user)->withSession(['_token' => $token])->post('/tape-chart/quick-book', [
            '_token' => $token,
            'first_name' => 'Elena',
            'last_name' => 'Vance',
            'email' => 'elena@example.com',
            'room_id' => $room1->id,
            'check_in_date' => '2026-12-04',
            'check_out_date' => '2026-12-06',
        ], $headers)->assertStatus(302);

        $rr = ReservationRoom::withoutGlobalScopes()->where('room_id', $room1->id)->first();
        $this->assertNotNull($rr);

        $this->actingAs($user)->get('/tape-chart')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Operations/TapeChart')
                ->where("matrix.reservations.{$rr->id}.guest_name", 'Elena Vance')
            );

        $this->actingAs($user)->withSession(['_token' => $token])->post('/tape-chart/move', [
            '_token' => $token,
            'reservation_room_id' => $rr->id,
            'target_room_id' => $room2->id,
        ], $headers)->assertStatus(302);

        $this->assertSame(
            2,
            RoomNight::withoutGlobalScopes()->where('reservation_room_id', $rr->id)->where('room_id', $room2->id)->count()
        );
    }
}

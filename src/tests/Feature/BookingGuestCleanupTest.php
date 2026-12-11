<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Events\TapeChartUpdated;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypeDailyInventory;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * The public booking engine and the tape chart quick-book created the guest profile before the
 * reservation. When the reservation then failed (the last unit sold a moment earlier, or any other
 * error) the guest's name, email and phone stayed behind with no booking. A guest created only for
 * a booking is now removed when that booking fails, as the front desk booking already did.
 */
class BookingGuestCleanupTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'guest-cleanup-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $roomType;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);
        Mail::fake();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Cleanup Co', 'slug' => 'kala-cleanup-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Sidemen',
            'code' => 'GC' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'current_business_date' => '2026-12-05',
        ]);
        $this->roomType = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'VIL',
            'name' => 'Rice Field Villa',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_500_000,
            'currency_code' => 'IDR',
        ]);
        $this->room = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $this->roomType->id,
            'room_number' => 'V1',
            'is_active' => true,
        ]);

        // The only unit is free on the room itself but already sold for the 11th to a booking that
        // has no room assigned yet, so the reservation is refused only once it is being created.
        foreach (['2026-12-10' => 0, '2026-12-11' => 1] as $date => $booked) {
            RoomTypeDailyInventory::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->roomType->id,
                'stay_date' => $date,
                'total_rooms' => 1,
                'ooo_rooms' => 0,
                'booked_count' => $booked,
            ]);
        }
    }

    private function guestCount(): int
    {
        return Guest::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count();
    }

    public function test_a_failed_online_booking_leaves_no_guest_behind(): void
    {
        $this->withSession(['_token' => self::TOKEN])
            ->post("/book/{$this->property->code}/checkout", [
                '_token' => self::TOKEN,
                'room_type_id' => $this->roomType->id,
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
                'adults' => 2,
                'first_name' => 'Nyoman',
                'last_name' => 'Gagal',
                'email' => 'nyoman@guest.test',
                'phone' => '+628111222333',
            ], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
        $this->assertSame(0, $this->guestCount());
    }

    public function test_a_failed_quick_book_leaves_no_guest_behind(): void
    {
        $owner = new User;
        $owner->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Owner',
            'email' => 'owner.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($owner, 'owner');

        $this->actingAs($owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post('/tape-chart/quick-book', [
                '_token' => self::TOKEN,
                'first_name' => 'Made',
                'last_name' => 'Gagal',
                'email' => 'made@guest.test',
                'room_id' => $this->room->id,
                'check_in_date' => '2026-12-10',
                'check_out_date' => '2026-12-12',
            ], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertRedirect()
            ->assertSessionHas('error');

        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
        $this->assertSame(0, $this->guestCount());
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * What the desk needs to see on each row of its day without opening the booking: where it came
 * from, whether the guest's ID is on file, VIP or blacklist flags, the booking's notes, and
 * whether an arrival is a day late or a departure is overdue.
 */
class FrontDeskRowDetailsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'front-desk-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    /** @var array<string, Room> */
    private array $rooms = [];

    private User $frontDesk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Rows Co', 'slug' => 'kala-rows-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->makeProperty('UBD');
        $this->deluxe = $this->makeType($this->property);
        foreach (['101', '102', '103', '104', '105'] as $number) {
            $this->rooms[$number] = $this->makeRoom($this->property, $this->deluxe, $number);
        }
        $this->horizon($this->deluxe);

        $this->frontDesk = new User;
        $this->frontDesk->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Front Desk',
            'email' => 'fd.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($this->frontDesk, 'front_desk');
    }

    private function makeProperty(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => "Kala {$prefix}",
            'code' => $prefix . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function makeType(Property $property): RoomType
    {
        return RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
    }

    private function makeRoom(Property $property, RoomType $type, string $number): Room
    {
        return Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'room_type_id' => $type->id,
            'room_number' => $number,
        ]);
    }

    private function horizon(RoomType $type): void
    {
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    /** @param  list<Room|null>  $rooms */
    private function book(array $rooms, string $checkIn, string $checkOut, string $status = 'confirmed', ?Property $property = null): Reservation
    {
        $property ??= $this->property;
        $reservation = $this->asTenant(function () use ($rooms, $checkIn, $checkOut, $property): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Nyoman', 'last_name' => Str::random(6)]);

            return app(ReservationBookingService::class)->createReservation(
                $property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                array_map(fn (?Room $room): array => $room
                    ? ['room_type_id' => $room->room_type_id, 'room_id' => $room->id]
                    : ['room_type_id' => $this->deluxe->id], $rooms),
            );
        });

        if ($status !== 'confirmed') {
            $reservation->forceFill(['status' => $status])->save();
        }

        return $reservation->fresh();
    }

    private function submit(string $uri, ?Property $active = null)
    {
        return $this->actingAs($this->frontDesk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => ($active ?? $this->property)->id])
            ->post($uri, ['_token' => self::TOKEN], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function worklist()
    {
        $this->withoutVite();

        return $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/front-desk')
            ->assertOk();
    }

    public function test_rows_carry_source_id_flags_and_notes(): void
    {
        $vip = $this->book([$this->rooms['101']], '2026-12-10', '2026-12-12');
        Guest::withoutGlobalScopes()->findOrFail($vip->primary_guest_id)->forceFill(['is_vip' => true, 'id_number_hash' => hash('sha256', 'X1234567'), 'doc_type' => 'PASSPORT', 'issuing_country' => 'AU'])->save();
        $vip->forceFill(['source' => 'booking_com', 'notes' => "Late arrival around 23:00\nNeeds airport pickup"])->save();
        $plain = $this->book([$this->rooms['102']], '2026-12-10', '2026-12-13');
        Guest::withoutGlobalScopes()->findOrFail($plain->primary_guest_id)->forceFill(['is_blacklisted' => true, 'blacklist_reason' => 'Damage'])->save();

        $this->worklist()->assertInertia(function (AssertableInertia $page) use ($vip, $plain): void {
            $rows = collect($page->toArray()['props']['arrivals'])->keyBy('id');
            $this->assertSame('booking_com', $rows[$vip->id]['source']);
            $this->assertTrue($rows[$vip->id]['has_id']);
            $this->assertTrue($rows[$vip->id]['is_vip']);
            $this->assertFalse($rows[$vip->id]['is_blacklisted']);
            $this->assertSame("Late arrival around 23:00\nNeeds airport pickup", $rows[$vip->id]['notes']);
            $this->assertFalse($rows[$plain->id]['has_id']);
            $this->assertTrue($rows[$plain->id]['is_blacklisted']);
            $this->assertNull($rows[$plain->id]['notes']);
            $this->assertFalse($rows[$vip->id]['late']);
        });
    }

    public function test_a_late_arrival_and_an_overdue_departure_are_marked(): void
    {
        $late = $this->book([$this->rooms['103']], '2026-12-09', '2026-12-12');
        $overdue = $this->book([$this->rooms['104']], '2026-12-07', '2026-12-09', 'checked_in');
        $today = $this->book([$this->rooms['105']], '2026-12-08', '2026-12-10', 'checked_in');

        $this->worklist()->assertInertia(function (AssertableInertia $page) use ($late, $overdue, $today): void {
            $props = $page->toArray()['props'];
            $arrivals = collect($props['arrivals'])->keyBy('id');
            $departures = collect($props['departures'])->keyBy('id');
            $this->assertTrue($arrivals[$late->id]['late']);
            $this->assertTrue($departures[$overdue->id]['overdue']);
            $this->assertFalse($departures[$today->id]['overdue']);
        });
    }
}

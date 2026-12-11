<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\ReservationRoomRate;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\TaxRule;
use App\Models\Tenant;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Stays booked before totals carried taxes still hold the room price alone, so their fees and
 * deposits would be taken on the smaller amount. kala:recompute-stay-totals brings the open direct
 * stays in line: it only reports by default, writes with --apply, and never touches OTA bookings,
 * closed stays, or stays whose nightly prices were never locked.
 */
class RecomputeStayTotalsCommandTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    /** @var array<int, list<Room>> rooms per property id */
    private array $rooms = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Recompute Co', 'slug' => 'kala-recompute-' . Str::random(4), 'status' => 'active']);
        $this->property = $this->makeProperty('RC');
    }

    private function makeProperty(string $prefix): Property
    {
        $property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => "Kala {$prefix}",
            'code' => $prefix . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $type = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_000_000,
        ]);
        foreach (['101', '102', '103', '104', '105'] as $number) {
            $this->rooms[$property->id][] = Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $property->id,
                'room_type_id' => $type->id,
                'room_number' => $number,
            ]);
        }
        // Service 10% then PB1 10% on top: one night of 1,000,000 costs 1,210,000.
        TaxRule::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'code' => 'SVC', 'name' => 'Service', 'rate_bps' => 1000, 'calculation_order' => 1]);
        TaxRule::withoutGlobalScopes()->create(['tenant_id' => $this->tenant->id, 'property_id' => $property->id, 'code' => 'PB1', 'name' => 'PB1', 'rate_bps' => 1000, 'calculation_order' => 2, 'is_compound' => true]);
        app(TenantContext::class)->runAs($this->tenant, fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($type, CarbonImmutable::parse('2026-12-01'), 2));

        return $property;
    }

    /** A 2-night stay whose total was stored the old way: the room price alone (2,000,000). */
    private function legacyStay(Property $property, int $roomIndex, string $status = 'confirmed', string $source = 'direct'): Reservation
    {
        $reservation = app(TenantContext::class)->runAs($this->tenant, function () use ($property, $roomIndex, $source): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Wayan', 'last_name' => Str::random(5)]);
            $room = $this->rooms[$property->id][$roomIndex];

            return app(ReservationBookingService::class)->createReservation(
                $property,
                $guest,
                CarbonImmutable::parse('2026-12-12'),
                CarbonImmutable::parse('2026-12-14'),
                [['room_type_id' => $room->room_type_id, 'room_id' => $room->id]],
                $source,
            );
        });
        Reservation::withoutGlobalScopes()->whereKey($reservation->id)->update(['status' => $status, 'estimated_total_minor' => 2_000_000]);

        return $reservation;
    }

    private function storedTotal(Reservation $reservation): int
    {
        return (int) Reservation::withoutGlobalScopes()->whereKey($reservation->id)->value('estimated_total_minor');
    }

    public function test_by_default_it_only_reports_what_would_change(): void
    {
        $stay = $this->legacyStay($this->property, 0);

        $this->artisan('kala:recompute-stay-totals')
            ->expectsOutputToContain("{$stay->confirmation_code}: 2000000 -> 2420000")
            ->expectsOutputToContain('dry run')
            ->assertExitCode(0);

        $this->assertSame(2_000_000, $this->storedTotal($stay));
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->where('action', 'reservation.total_recomputed')->count());
    }

    public function test_apply_updates_open_direct_stays_only(): void
    {
        $confirmed = $this->legacyStay($this->property, 0);
        $inHouse = $this->legacyStay($this->property, 1, 'checked_in', 'walk_in');
        $cancelled = $this->legacyStay($this->property, 2, 'cancelled');
        $departed = $this->legacyStay($this->property, 3, 'checked_out');
        $ota = $this->legacyStay($this->property, 4, 'confirmed', 'booking_com');

        $this->artisan('kala:recompute-stay-totals', ['--apply' => true])->assertExitCode(0);

        $this->assertSame(2_420_000, $this->storedTotal($confirmed));
        $this->assertSame(2_420_000, $this->storedTotal($inHouse));
        $this->assertSame(2_000_000, $this->storedTotal($cancelled));
        $this->assertSame(2_000_000, $this->storedTotal($departed));
        $this->assertSame(2_000_000, $this->storedTotal($ota));

        $log = AuditLog::withoutGlobalScopes()->where('action', 'reservation.total_recomputed')->where('auditable_id', $confirmed->id)->firstOrFail();
        $this->assertSame(2_000_000, (int) $log->metadata['from']);
        $this->assertSame(2_420_000, (int) $log->metadata['to']);
        $this->assertSame(2, AuditLog::withoutGlobalScopes()->where('action', 'reservation.total_recomputed')->count());
    }

    public function test_stays_without_locked_prices_are_skipped(): void
    {
        $stay = $this->legacyStay($this->property, 0);
        // Booked before nightly prices were locked: nothing reliable to recompute from.
        ReservationRoomRate::withoutGlobalScopes()
            ->whereIn('reservation_room_id', ReservationRoom::withoutGlobalScopes()->where('reservation_id', $stay->id)->select('id'))
            ->delete();

        $this->artisan('kala:recompute-stay-totals', ['--apply' => true])
            ->expectsOutputToContain("{$stay->confirmation_code}: skipped")
            ->assertExitCode(0);

        $this->assertSame(2_000_000, $this->storedTotal($stay));
    }

    public function test_it_can_be_limited_to_one_property_by_code(): void
    {
        $here = $this->legacyStay($this->property, 0);
        $branch = $this->makeProperty('BR');
        $there = $this->legacyStay($branch, 0);

        $this->artisan('kala:recompute-stay-totals', ['--apply' => true, '--property' => $this->property->code])->assertExitCode(0);

        $this->assertSame(2_420_000, $this->storedTotal($here));
        $this->assertSame(2_000_000, $this->storedTotal($there));
    }
}

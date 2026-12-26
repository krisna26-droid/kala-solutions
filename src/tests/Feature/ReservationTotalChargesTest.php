<?php

declare(strict_types=1);

namespace Tests\Feature;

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
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * The reservation page shows what the stay costs now: the nights still to come and everything
 * already charged to its folios, extras included. The total at booking left out extras added later,
 * so a stay could read "total 500,000, paid 750,000" with nothing owed.
 */
class ReservationTotalChargesTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    public function test_the_page_shows_the_total_with_extras_charged_after_booking(): void
    {
        $tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Totals', 'slug' => 'kala-totals-' . Str::random(4), 'status' => 'active']);
        $property = Property::create([
            'tenant_id' => $tenant->id, 'name' => 'Kala Totals', 'code' => 'TT' . Str::upper(Str::random(4)),
            'timezone' => 'Asia/Makassar', 'currency_code' => 'IDR', 'current_business_date' => '2026-12-10',
        ]);
        $type = RoomType::create([
            'tenant_id' => $tenant->id, 'property_id' => $property->id,
            'code' => 'DLX', 'name' => 'Deluxe', 'max_occupancy' => 2, 'base_rate_minor' => 500_000,
        ]);
        Room::create(['tenant_id' => $tenant->id, 'property_id' => $property->id, 'room_type_id' => $type->id, 'room_number' => '101']);

        $reservation = app(TenantContext::class)->runAs($tenant, function () use ($tenant, $property, $type): Reservation {
            app(InventoryHorizonService::class)->generateHorizonForRoomType($type, CarbonImmutable::parse('2026-12-01'), 2);
            $reservation = app(ReservationBookingService::class)->createReservation(
                $property,
                Guest::create(['tenant_id' => $tenant->id, 'first_name' => 'Budi', 'last_name' => 'Tester']),
                CarbonImmutable::parse('2026-12-10'),
                CarbonImmutable::parse('2026-12-11'),
                [['room_type_id' => $type->id]],
            );
            $folio = app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
            app(FolioService::class)->postAddonCharge($folio, 'Airport pickup', 250_000, '2026-12-10', false);

            return $reservation->fresh();
        });

        $staff = $this->grantRole(User::factory()->create(['tenant_id' => $tenant->id]), 'front_desk');
        $this->withoutVite();
        $this->actingAs($staff)->withSession(['active_property_id' => $property->id])
            ->get("/reservations/{$reservation->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('reservation.estimated_total_minor', 500_000)
                ->where('totals.total_minor', 750_000)
                ->where('totals.paid_minor', 0));
    }
}

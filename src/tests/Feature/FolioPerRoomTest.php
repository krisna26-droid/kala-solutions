<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Services\Finance\ManualNightAuditService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C1.6c: a group can be billed per room. Each room gets its own folio, Night Audit posts each
 * room's nights there, and the original folio stays the master for shared charges.
 */
class FolioPerRoomTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'folio-room-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    /** @var list<Room> */
    private array $rooms = [];

    private User $frontDesk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Folio Co', 'slug' => 'kala-folio-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Canggu',
            'code' => 'CGU' . Str::upper(Str::random(3)),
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
        foreach (['101', '102', '103'] as $number) {
            $this->rooms[] = Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $this->deluxe->id,
                'room_number' => $number,
            ]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2));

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

    /** @param  list<int>  $roomIndexes */
    private function book(array $roomIndexes = [0, 1], string $checkIn = '2026-12-10', string $checkOut = '2026-12-12'): Reservation
    {
        return $this->asTenant(function () use ($roomIndexes, $checkIn, $checkOut): Reservation {
            $guest = Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Gede', 'last_name' => Str::random(5)]);

            return app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse($checkIn),
                CarbonImmutable::parse($checkOut),
                array_map(fn (int $i): array => ['room_type_id' => $this->deluxe->id, 'room_id' => $this->rooms[$i]->id], $roomIndexes),
            );
        });
    }

    private function submit(string $uri, array $payload = [])
    {
        return $this->actingAs($this->frontDesk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function roomStays(Reservation $reservation)
    {
        return ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->orderBy('id')->get();
    }

    private function folios(Reservation $reservation)
    {
        return Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->orderBy('id')->get();
    }

    private function runNightAudit(Reservation $reservation): void
    {
        $reservation->forceFill(['status' => 'checked_in'])->save();
        $this->asTenant(fn () => app(ManualNightAuditService::class)->run($this->property->fresh()));
    }

    private function roomCharges(Folio $folio): int
    {
        return (int) FolioEntry::withoutGlobalScopes()->where('folio_id', $folio->id)->where('entry_type', 'room_charge')->sum('amount_minor');
    }

    public function test_staff_splits_a_group_into_one_folio_per_room(): void
    {
        $reservation = $this->book();
        $this->asTenant(fn () => app(FolioService::class)->getOrCreatePrimaryFolio($reservation));

        $this->submit("/reservations/{$reservation->id}/folios/per-room")->assertSessionHasNoErrors();

        $folios = $this->folios($reservation);
        $this->assertCount(3, $folios);
        $this->assertNull($folios[0]->reservation_room_id);
        $this->assertEqualsCanonicalizing(
            $this->roomStays($reservation)->pluck('id')->all(),
            $folios->slice(1)->pluck('reservation_room_id')->map(fn ($id) => (int) $id)->all(),
        );
        $this->assertNotNull(AuditLog::withoutGlobalScopes()->where('action', 'reservation.folios_split')->where('auditable_id', $reservation->id)->first());

        $this->submit("/reservations/{$reservation->id}/folios/per-room")->assertSessionHasNoErrors();
        $this->assertCount(3, $this->folios($reservation));
    }

    public function test_night_audit_posts_each_room_to_its_own_folio(): void
    {
        $reservation = $this->book();
        $this->submit("/reservations/{$reservation->id}/folios/per-room")->assertSessionHasNoErrors();

        $this->runNightAudit($reservation);

        $folios = $this->folios($reservation);
        $master = $folios->firstWhere('reservation_room_id', null);
        $this->assertSame(0, $this->roomCharges($master));
        foreach ($folios->whereNotNull('reservation_room_id') as $roomFolio) {
            $this->assertSame(1_000_000, $this->roomCharges($roomFolio));
            $this->assertSame(1, FolioEntry::withoutGlobalScopes()
                ->where('folio_id', $roomFolio->id)
                ->where('reservation_room_id', $roomFolio->reservation_room_id)
                ->where('entry_type', 'room_charge')
                ->count());
        }
    }

    public function test_without_a_split_every_room_is_charged_to_the_shared_folio(): void
    {
        $reservation = $this->book();

        $this->runNightAudit($reservation);

        $folios = $this->folios($reservation);
        $this->assertCount(1, $folios);
        $this->assertSame(2_000_000, $this->roomCharges($folios->first()));
    }

    public function test_a_night_already_on_the_master_folio_is_not_charged_again(): void
    {
        $reservation = $this->book();
        $first = $this->roomStays($reservation)->first();
        $this->asTenant(function () use ($reservation, $first): void {
            $folioService = app(FolioService::class);
            $folioService->postRoomNightWithTaxes($folioService->getOrCreatePrimaryFolio($reservation), $first, '2026-12-10', 1_000_000);
        });
        $this->submit("/reservations/{$reservation->id}/folios/per-room")->assertSessionHasNoErrors();

        $this->runNightAudit($reservation);

        $total = (int) FolioEntry::withoutGlobalScopes()
            ->whereIn('folio_id', $this->folios($reservation)->pluck('id'))
            ->where('entry_type', 'room_charge')
            ->sum('amount_minor');
        $this->assertSame(2_000_000, $total);
    }

    public function test_a_room_added_after_the_split_gets_its_own_folio(): void
    {
        $reservation = $this->book([0, 1], '2026-12-12', '2026-12-14');
        $this->submit("/reservations/{$reservation->id}/folios/per-room")->assertSessionHasNoErrors();

        $this->submit("/reservations/{$reservation->id}/rooms", [
            'room_type_id' => $this->deluxe->id,
            'room_id' => $this->rooms[2]->id,
        ])->assertSessionHasNoErrors();

        $added = $this->roomStays($reservation)->last();
        $this->assertTrue(Folio::withoutGlobalScopes()->where('reservation_room_id', $added->id)->exists());
    }

    public function test_primary_folio_stays_the_master_for_shared_charges(): void
    {
        $reservation = $this->book();
        $this->submit("/reservations/{$reservation->id}/folios/per-room")->assertSessionHasNoErrors();

        $primary = $this->asTenant(fn () => app(FolioService::class)->getOrCreatePrimaryFolio($reservation));

        $this->assertNull($primary->reservation_room_id);
        $this->assertSame($this->folios($reservation)->first()->id, $primary->id);
    }

    public function test_single_room_and_closed_reservations_cannot_be_split(): void
    {
        $single = $this->book([0], '2026-12-12', '2026-12-14');
        $this->submit("/reservations/{$single->id}/folios/per-room")->assertSessionHasErrors('folios');

        $closed = $this->book([1, 2], '2026-12-12', '2026-12-14');
        $closed->forceFill(['status' => 'cancelled'])->save();
        $this->submit("/reservations/{$closed->id}/folios/per-room")->assertSessionHasErrors('folios');

        $this->assertSame(0, Folio::withoutGlobalScopes()->whereNotNull('reservation_room_id')->count());
    }

    public function test_detail_page_labels_room_folios_and_offers_the_split(): void
    {
        $this->withoutVite();
        $reservation = $this->book();

        $page = fn () => $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}");

        $page()->assertInertia(fn (AssertableInertia $p) => $p->where('actions.can_split_folios_per_room', true));

        $this->submit("/reservations/{$reservation->id}/folios/per-room")->assertSessionHasNoErrors();

        $page()->assertInertia(fn (AssertableInertia $p) => $p
            ->where('actions.can_split_folios_per_room', false)
            ->has('folios', 3)
            ->where('folios.0.room_number', null)
            ->where('folios.1.room_number', '101')
            ->where('folios.2.room_number', '102'));
    }
}

<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C1.3: edit the people and the booking details of a reservation — occupancy, source,
 * internal notes, primary guest contact and accompanying guests.
 */
class ReservationGuestsAndDetailsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'test-token';

    private Tenant $tenant;

    private Property $property;

    private Room $room;

    private Room $otherRoom;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Guests Group', 'slug' => 'kala-guests-' . Str::random(4)]);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Seminyak',
            'code' => 'SMY-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
        $type = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'DLX',
            'name' => 'Deluxe',
            'max_occupancy' => 3,
            'base_rate_minor' => 1_000_000,
        ]);
        $this->room = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $type->id,
            'room_number' => '101',
        ]);
        $this->otherRoom = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $type->id,
            'room_number' => '102',
        ]);
        $this->asTenant(fn () => app(InventoryHorizonService::class)
            ->generateHorizonForRoomType($type, CarbonImmutable::parse('2026-12-01'), 2));

        $this->staff = new User;
        $this->staff->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => 'Front Desk',
            'email' => 'fd.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($this->staff, 'front_desk');
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function book(string $status = 'confirmed', ?Room $room = null): Reservation
    {
        $room ??= $this->room;
        $reservation = $this->asTenant(function () use ($room): Reservation {
            $guest = Guest::create([
                'tenant_id' => $this->tenant->id,
                'first_name' => 'Komang',
                'last_name' => 'Ayu',
                'email' => 'komang@guest.test',
                'phone' => '+62811000000',
            ]);

            return app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse('2026-12-12'),
                CarbonImmutable::parse('2026-12-14'),
                [['room_type_id' => $room->room_type_id, 'room_id' => $room->id]],
                'direct',
            );
        });

        if ($status !== 'confirmed') {
            $reservation->forceFill(['status' => $status])->save();
        }

        return $reservation->fresh();
    }

    private function submit(string $uri, array $payload = [])
    {
        return $this->actingAs($this->staff)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function lastAudit(Reservation $reservation, string $action): ?AuditLog
    {
        return AuditLog::withoutGlobalScopes()
            ->where('action', $action)
            ->where('auditable_id', $reservation->id)
            ->latest('id')
            ->first();
    }

    public function test_new_reservations_default_to_two_adults_and_no_children(): void
    {
        $this->withoutVite();
        $reservation = $this->book();

        $this->actingAs($this->staff)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('reservation.adults', 2)
                ->where('reservation.children', 0)
                ->where('actions.can_edit_details', true)
                ->where('actions.can_edit_guests', true)
                ->has('source_options'));
    }

    public function test_staff_updates_occupancy_source_and_notes_and_only_changes_are_audited(): void
    {
        $reservation = $this->book();

        $this->submit("/reservations/{$reservation->id}/details", [
            'adults' => 2,
            'children' => 1,
            'source' => 'phone',
            'notes' => 'Honeymoon — flowers on arrival',
        ])->assertSessionHasNoErrors();

        $fresh = $reservation->fresh();
        $this->assertSame(2, (int) $fresh->adults);
        $this->assertSame(1, (int) $fresh->children);
        $this->assertSame('phone', $fresh->source);
        $this->assertSame('Honeymoon — flowers on arrival', $fresh->notes);

        $changes = $this->lastAudit($reservation, 'reservation.details_updated')->metadata['changes'];
        $this->assertEqualsCanonicalizing(['children', 'source', 'notes'], array_keys($changes));
        $this->assertSame(0, $changes['children']['from']);
        $this->assertSame(1, $changes['children']['to']);
        $this->assertSame('direct', $changes['source']['from']);
    }

    public function test_occupancy_cannot_exceed_room_capacity(): void
    {
        $reservation = $this->book();

        $this->submit("/reservations/{$reservation->id}/details", [
            'adults' => 3,
            'children' => 1,
            'source' => 'direct',
            'notes' => null,
        ])->assertSessionHasErrors('adults');

        $this->assertSame(2, (int) $reservation->fresh()->adults);
    }

    public function test_unknown_source_is_rejected(): void
    {
        $reservation = $this->book();

        $this->submit("/reservations/{$reservation->id}/details", [
            'adults' => 2,
            'children' => 0,
            'source' => 'telepathy',
        ])->assertSessionHasErrors('source');
    }

    public function test_closed_reservation_only_accepts_note_changes(): void
    {
        $reservation = $this->book('checked_out');

        $this->submit("/reservations/{$reservation->id}/details", [
            'adults' => 1,
            'children' => 0,
            'source' => 'direct',
            'notes' => 'Left a sunglasses at the pool',
        ])->assertSessionHasErrors('details');

        $this->submit("/reservations/{$reservation->id}/details", [
            'adults' => 2,
            'children' => 0,
            'source' => 'direct',
            'notes' => 'Left a sunglasses at the pool',
        ])->assertSessionHasNoErrors();

        $this->assertSame('Left a sunglasses at the pool', $reservation->fresh()->notes);
    }

    public function test_primary_guest_contact_can_be_corrected_without_personal_data_in_the_audit(): void
    {
        $reservation = $this->book();

        $this->submit("/reservations/{$reservation->id}/guest", [
            'first_name' => 'Komang',
            'last_name' => 'Ayu Lestari',
            'email' => 'komang.lestari@guest.test',
            'phone' => '+62811999999',
        ])->assertSessionHasNoErrors();

        $guest = Guest::withoutGlobalScopes()->find($reservation->primary_guest_id);
        $this->assertSame('Ayu Lestari', $guest->last_name);
        $this->assertSame('komang.lestari@guest.test', $guest->email);
        $this->assertSame('+62811999999', $guest->phone);

        $log = $this->lastAudit($reservation, 'reservation.guest_updated');
        $this->assertEqualsCanonicalizing(['last_name', 'email', 'phone'], $log->metadata['fields']);
        $this->assertStringNotContainsString('lestari', strtolower(json_encode($log->metadata)));
    }

    public function test_accompanying_guest_can_be_added_and_removed(): void
    {
        $this->withoutVite();
        $reservation = $this->book();

        $this->submit("/reservations/{$reservation->id}/guests", [
            'first_name' => 'Ketut',
            'last_name' => 'Ayu',
        ])->assertSessionHasNoErrors();

        $link = ReservationGuest::withoutGlobalScopes()
            ->where('reservation_id', $reservation->id)
            ->where('is_primary', false)
            ->first();
        $this->assertNotNull($link);

        $this->actingAs($this->staff)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('additional_guests', 1)
                ->where('additional_guests.0.id', $link->guest_id)
                ->where('additional_guests.0.full_name', 'Ketut Ayu'));

        $this->submit("/reservations/{$reservation->id}/guests/{$link->guest_id}/remove")->assertSessionHasNoErrors();

        $this->assertFalse(ReservationGuest::withoutGlobalScopes()->whereKey($link->id)->exists());
        $this->assertTrue(Guest::withoutGlobalScopes()->whereKey($link->guest_id)->exists());
        $this->assertNotNull($this->lastAudit($reservation, 'reservation.guest_removed'));
    }

    public function test_primary_guest_cannot_be_removed(): void
    {
        $reservation = $this->book();

        $this->submit("/reservations/{$reservation->id}/guests/{$reservation->primary_guest_id}/remove")
            ->assertSessionHasErrors('guests');

        $this->assertTrue(ReservationGuest::withoutGlobalScopes()
            ->where('reservation_id', $reservation->id)
            ->where('guest_id', $reservation->primary_guest_id)
            ->exists());
    }

    public function test_guest_of_another_reservation_cannot_be_removed_through_this_one(): void
    {
        $reservation = $this->book();
        $other = $this->book('confirmed', $this->otherRoom);
        $this->submit("/reservations/{$other->id}/guests", ['first_name' => 'Wayan', 'last_name' => 'Other'])->assertSessionHasNoErrors();
        $otherGuestId = ReservationGuest::withoutGlobalScopes()->where('reservation_id', $other->id)->where('is_primary', false)->value('guest_id');

        $this->submit("/reservations/{$reservation->id}/guests/{$otherGuestId}/remove")->assertNotFound();
    }

    public function test_guests_cannot_be_changed_on_a_cancelled_reservation(): void
    {
        $reservation = $this->book('cancelled');

        $this->submit("/reservations/{$reservation->id}/guests", ['first_name' => 'Late', 'last_name' => 'Add'])
            ->assertSessionHasErrors('guests');
        $this->submit("/reservations/{$reservation->id}/guest", ['first_name' => 'X', 'last_name' => 'Y'])
            ->assertSessionHasErrors('guests');
    }
}

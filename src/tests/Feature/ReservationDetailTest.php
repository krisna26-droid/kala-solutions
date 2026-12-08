<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\PaymentTransaction;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\ReservationRoom;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C1.1: reservation detail page — one place for guest, stay, folios, payments and history.
 */
class ReservationDetailTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();

        $this->tenant = $this->createTenant('Kala Detail Group');
        $this->property = $this->createProperty($this->tenant, 'Canggu');
        $this->staff = $this->createUser($this->tenant, 'front_desk');
    }

    private function createTenant(string $name): Tenant
    {
        return Tenant::create(['uuid' => (string) Str::uuid(), 'name' => $name, 'slug' => Str::slug($name) . '-' . Str::random(4)]);
    }

    private function createProperty(Tenant $tenant, string $label): Property
    {
        return Property::create([
            'tenant_id' => $tenant->id,
            'name' => "Kala {$label}",
            'code' => strtoupper(substr($label, 0, 3)) . '-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function createUser(Tenant $tenant, string $role): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $tenant->id,
            'name' => ucfirst(str_replace('_', ' ', $role)) . ' Staff',
            'email' => $role . '.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();

        return $this->grantRole($user, $role);
    }

    /** @return array{reservation: Reservation, folio: Folio|null, guest: Guest} */
    private function createReservation(Property $property, bool $withFolio = true): array
    {
        $type = RoomType::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'code' => 'DLX-' . Str::upper(Str::random(3)),
            'name' => 'Deluxe Garden',
            'max_occupancy' => 2,
            'base_rate_minor' => 900_000,
        ]);
        $room = Room::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'room_type_id' => $type->id,
            'room_number' => (string) random_int(100, 999),
        ]);
        $guest = Guest::create([
            'tenant_id' => $property->tenant_id,
            'first_name' => 'Wayan',
            'last_name' => 'Sudarma',
            'email' => 'wayan@guest.test',
            'phone' => '+6281234567890',
            'doc_type' => 'passport',
            'issuing_country' => 'AU',
            'id_number_encrypted' => 'PA9876543',
        ]);
        $reservation = Reservation::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'confirmation_code' => 'RES-' . Str::upper(Str::random(6)),
            'primary_guest_id' => $guest->id,
            'status' => 'confirmed',
            'check_in_date' => '2026-12-10',
            'check_out_date' => '2026-12-13',
            'currency_code' => 'IDR',
            'estimated_total_minor' => 2_700_000,
            'source' => 'phone',
            'notes' => 'Late arrival around 23:00',
        ]);
        $reservationRoom = ReservationRoom::create([
            'tenant_id' => $property->tenant_id,
            'property_id' => $property->id,
            'reservation_id' => $reservation->id,
            'room_type_id' => $type->id,
            'room_id' => $room->id,
            'check_in_date' => '2026-12-10',
            'check_out_date' => '2026-12-13',
            'status' => 'active',
        ]);
        ReservationGuest::create([
            'tenant_id' => $property->tenant_id,
            'reservation_id' => $reservation->id,
            'reservation_room_id' => $reservationRoom->id,
            'guest_id' => $guest->id,
            'is_primary' => true,
        ]);

        $folio = null;
        if ($withFolio) {
            $folio = Folio::create([
                'tenant_id' => $property->tenant_id,
                'property_id' => $property->id,
                'reservation_id' => $reservation->id,
                'folio_number' => 'FOL-' . $reservation->confirmation_code,
                'currency_code' => 'IDR',
                'status' => 'open',
            ]);
            foreach ([['room_charge', 900_000], ['payment_cash', -500_000]] as [$type_, $amount]) {
                FolioEntry::create([
                    'tenant_id' => $property->tenant_id,
                    'property_id' => $property->id,
                    'folio_id' => $folio->id,
                    'business_date' => '2026-12-10',
                    'entry_type' => $type_,
                    'description' => $type_,
                    'amount_minor' => $amount,
                    'currency_code' => 'IDR',
                ]);
            }
        }

        return ['reservation' => $reservation, 'folio' => $folio, 'guest' => $guest];
    }

    private function viewAs(User $user, Reservation $reservation, ?Property $active = null)
    {
        return $this->actingAs($user)
            ->withSession(['active_property_id' => ($active ?? $this->property)->id])
            ->get("/reservations/{$reservation->id}");
    }

    public function test_staff_sees_guest_stay_folio_and_available_actions(): void
    {
        ['reservation' => $reservation, 'folio' => $folio, 'guest' => $guest] = $this->createReservation($this->property);

        $this->viewAs($this->staff, $reservation)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Reservations/Show')
                ->where('reservation.id', $reservation->id)
                ->where('reservation.confirmation_code', $reservation->confirmation_code)
                ->where('reservation.status', 'confirmed')
                ->where('reservation.source', 'phone')
                ->where('reservation.notes', 'Late arrival around 23:00')
                ->where('reservation.nights', 3)
                ->where('reservation.check_in_date', '2026-12-10')
                ->where('reservation.check_out_date', '2026-12-13')
                ->where('guest.id', $guest->id)
                ->where('guest.full_name', 'Wayan Sudarma')
                ->where('guest.email', 'wayan@guest.test')
                ->where('guest.has_id_document', true)
                ->has('rooms', 1)
                ->where('rooms.0.room_type', 'Deluxe Garden')
                ->where('rooms.0.nights', 3)
                ->has('folios', 1)
                ->where('folios.0.id', $folio->id)
                ->where('folios.0.balance_minor', 400_000)
                ->where('actions.can_check_in', true)
                ->where('actions.can_cancel', true)
                ->where('actions.can_no_show', true)
                ->where('actions.can_check_out', false));
    }

    public function test_guest_identity_number_never_reaches_the_browser(): void
    {
        ['reservation' => $reservation] = $this->createReservation($this->property);

        $this->viewAs($this->staff, $reservation)
            ->assertOk()
            ->assertDontSee('PA9876543', false)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('guest.id_number')
                ->missing('guest.id_number_encrypted'));
    }

    public function test_viewing_does_not_create_a_folio(): void
    {
        ['reservation' => $reservation] = $this->createReservation($this->property, withFolio: false);

        $this->viewAs($this->staff, $reservation)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('folios', 0));

        $this->assertSame(0, Folio::withoutGlobalScopes()->where('reservation_id', $reservation->id)->count());
    }

    public function test_history_lists_status_changes_with_actor(): void
    {
        ['reservation' => $reservation] = $this->createReservation($this->property);
        AuditLog::withoutGlobalScopes()->create([
            'tenant_id' => $this->tenant->id,
            'actor_id' => $this->staff->id,
            'action' => 'reservation.checked_in',
            'auditable_type' => Reservation::class,
            'auditable_id' => $reservation->id,
            'metadata' => ['confirmation_code' => $reservation->confirmation_code],
        ]);

        $this->viewAs($this->staff, $reservation)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('history', 2)
                ->where('history.0.action', 'reservation.created')
                ->where('history.1.action', 'reservation.checked_in')
                ->where('history.1.actor_name', $this->staff->name));
    }

    public function test_card_holds_and_payments_on_the_folio_are_listed(): void
    {
        ['reservation' => $reservation, 'folio' => $folio] = $this->createReservation($this->property);
        PaymentTransaction::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'folio_id' => $folio->id,
            'provider' => 'xendit',
            'external_reference' => 'CAN-HOLD-TEST-1',
            'amount_minor' => 1_000_000,
            'authorized_amount_minor' => 1_000_000,
            'currency' => 'IDR',
            'status' => PaymentTransaction::STATUS_AUTHORIZED,
            'capture_method' => 'manual',
            'purpose' => 'deposit',
        ]);

        $this->viewAs($this->staff, $reservation)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('payments', 1)
                ->where('payments.0.external_reference', 'CAN-HOLD-TEST-1')
                ->where('payments.0.status', 'authorized')
                ->where('payments.0.purpose', 'deposit')
                ->where('payments.0.authorized_amount_minor', 1_000_000));
    }

    public function test_checked_in_reservation_offers_check_out_only(): void
    {
        ['reservation' => $reservation] = $this->createReservation($this->property);
        $reservation->forceFill(['status' => 'checked_in'])->save();

        $this->viewAs($this->staff, $reservation)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('actions.can_check_in', false)
                ->where('actions.can_cancel', false)
                ->where('actions.can_no_show', false)
                ->where('actions.can_check_out', true));
    }

    public function test_reservation_of_another_property_in_the_same_tenant_is_not_found(): void
    {
        $otherProperty = $this->createProperty($this->tenant, 'Sanur');
        ['reservation' => $reservation] = $this->createReservation($otherProperty);

        $this->viewAs($this->staff, $reservation, $this->property)->assertNotFound();
    }

    public function test_reservation_of_another_tenant_is_not_found(): void
    {
        $otherTenant = $this->createTenant('Other Hotel Group');
        $otherProperty = $this->createProperty($otherTenant, 'Amed');
        ['reservation' => $reservation] = $this->createReservation($otherProperty);

        $this->viewAs($this->staff, $reservation)->assertNotFound();
    }

    public function test_role_without_operations_permission_is_forbidden(): void
    {
        ['reservation' => $reservation] = $this->createReservation($this->property);
        $housekeeper = $this->createUser($this->tenant, 'housekeeping');

        $this->viewAs($housekeeper, $reservation)->assertForbidden();
    }
}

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
use App\Models\RoomNight;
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
 * C2.2: check-in wizard. Staff assign clean rooms, record the guest's identity document and see
 * what is still owed before handing over the key. Properties can make an ID mandatory.
 */
class CheckInWizardTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'check-in-token';

    private Tenant $tenant;

    private Property $property;

    private RoomType $deluxe;

    private RoomType $suite;

    /** @var array<string, Room> */
    private array $rooms = [];

    private User $frontDesk;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Wizard Co', 'slug' => 'kala-wizard-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Ubud',
            'code' => 'UBW' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->deluxe = $this->type('DLX', 'Deluxe', 1_000_000);
        $this->suite = $this->type('STE', 'Suite', 2_000_000);
        foreach (['101' => $this->deluxe, '102' => $this->deluxe, '103' => $this->deluxe, '201' => $this->suite] as $number => $type) {
            $this->rooms[(string) $number] = Room::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $type->id,
                'room_number' => (string) $number,
            ]);
        }
        $this->asTenant(function (): void {
            $horizon = app(InventoryHorizonService::class);
            $horizon->generateHorizonForRoomType($this->deluxe, CarbonImmutable::parse('2026-12-01'), 2);
            $horizon->generateHorizonForRoomType($this->suite, CarbonImmutable::parse('2026-12-01'), 2);
        });

        $this->frontDesk = $this->user('front_desk');
    }

    private function type(string $code, string $name, int $rate): RoomType
    {
        return RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => $code,
            'name' => $name,
            'max_occupancy' => 2,
            'base_rate_minor' => $rate,
        ]);
    }

    private function user(string $role): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $this->tenant->id,
            'name' => ucfirst($role),
            'email' => $role . '.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
        ])->save();
        $this->grantRole($user, $role);

        return $user;
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function requireId(): void
    {
        $this->property->forceFill(['require_id_at_check_in' => true])->save();
    }

    /** Unassigned deluxe arrival for today, guest without an ID on file unless given. */
    private function arrival(?Room $room = null, bool $withId = false): Reservation
    {
        return $this->asTenant(function () use ($room, $withId): Reservation {
            $guest = Guest::create(array_filter([
                'tenant_id' => $this->tenant->id,
                'first_name' => 'Made',
                'last_name' => 'Wirawan',
                'doc_type' => $withId ? 'PASSPORT' : null,
                'issuing_country' => $withId ? 'AU' : null,
                'id_number_encrypted' => $withId ? 'PA1234567' : null,
            ]));

            return app(ReservationBookingService::class)->createReservation(
                $this->property,
                $guest,
                CarbonImmutable::parse('2026-12-10'),
                CarbonImmutable::parse('2026-12-12'),
                [$room ? ['room_type_id' => $room->room_type_id, 'room_id' => $room->id] : ['room_type_id' => $this->deluxe->id]],
            );
        });
    }

    private function roomStay(Reservation $reservation): ReservationRoom
    {
        return ReservationRoom::withoutGlobalScopes()->where('reservation_id', $reservation->id)->firstOrFail();
    }

    private function checkIn(Reservation $reservation, array $payload = [], ?User $as = null)
    {
        return $this->actingAs($as ?? $this->frontDesk)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post("/reservations/{$reservation->id}/check-in", ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    public function test_wizard_shows_rooms_to_assign_identity_and_what_is_owed(): void
    {
        $this->withoutVite();
        $this->requireId();
        $this->rooms['102']->forceFill(['housekeeping_status' => 'dirty'])->save();
        $reservation = $this->arrival();

        $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}/check-in")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('FrontDesk/CheckIn')
                ->where('reservation.confirmation_code', $reservation->confirmation_code)
                ->where('rooms.0.room_number', null)
                ->where('rooms.0.candidates', fn ($candidates) => collect($candidates)->pluck('room_number')->values()->all() === ['101', '103'])
                ->where('guest.has_id_document', false)
                ->where('id_required', true)
                ->where('payment.balance_minor', 0)
                ->where('payment.estimated_total_minor', 2_000_000)
                ->missing('guest.id_number'));
    }

    public function test_money_paid_ahead_is_not_mistaken_for_a_settled_stay(): void
    {
        $this->withoutVite();
        $reservation = $this->arrival();
        $folio = $this->asTenant(fn (): Folio => Folio::query()->where('reservation_id', $reservation->id)->first() ?? Folio::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'reservation_id' => $reservation->id,
            'folio_number' => 'FOL-' . $reservation->confirmation_code,
            'currency_code' => 'IDR',
            'status' => 'open',
        ]));
        $post = fn (string $type, int $amount, ?int $reverses = null): FolioEntry => $this->asTenant(fn (): FolioEntry => FolioEntry::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'folio_id' => $folio->id,
            'business_date' => '2026-12-09',
            'entry_type' => $type,
            'description' => $type,
            'amount_minor' => $amount,
            'currency_code' => 'IDR',
            'reversed_entry_id' => $reverses,
        ]));

        // A deposit, a second payment that was reversed, and part of the deposit handed back.
        $post('payment_transfer', -800_000);
        $wrong = $post('payment_cash', -300_000);
        $post('reversal', 300_000, $wrong->id);
        $post('refund_transfer', 200_000);

        $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}/check-in")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payment.estimated_total_minor', 2_000_000)
                ->where('payment.balance_minor', -600_000)
                ->where('payment.paid_minor', 600_000)
                ->where('payment.to_pay_minor', 1_400_000));
    }

    public function test_charges_posted_beyond_the_estimate_are_still_to_pay(): void
    {
        $this->withoutVite();
        $reservation = $this->arrival();
        $folio = $this->asTenant(fn (): Folio => Folio::query()->where('reservation_id', $reservation->id)->first() ?? Folio::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'reservation_id' => $reservation->id,
            'folio_number' => 'FOL-' . $reservation->confirmation_code,
            'currency_code' => 'IDR',
            'status' => 'open',
        ]));
        foreach ([['room_charge', 2_000_000], ['addon', 500_000], ['payment_edc', -1_000_000]] as [$type, $amount]) {
            $this->asTenant(fn (): FolioEntry => FolioEntry::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'folio_id' => $folio->id,
                'business_date' => '2026-12-10',
                'entry_type' => $type,
                'description' => $type,
                'amount_minor' => $amount,
                'currency_code' => 'IDR',
            ]));
        }

        $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get("/reservations/{$reservation->id}/check-in")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payment.paid_minor', 1_000_000)
                ->where('payment.to_pay_minor', 1_500_000));
    }

    public function test_assigning_a_room_and_recording_the_id_checks_the_guest_in(): void
    {
        $this->requireId();
        $reservation = $this->arrival();
        $stay = $this->roomStay($reservation);

        $this->checkIn($reservation, [
            'room_assignments' => [$stay->id => $this->rooms['103']->id],
            'doc_type' => 'PASSPORT',
            'issuing_country' => 'au',
            'id_number' => 'PA7654321',
        ])->assertSessionHasNoErrors();

        $this->assertSame('checked_in', $reservation->fresh()->status);
        $this->assertSame($this->rooms['103']->id, (int) $stay->fresh()->room_id);
        $this->assertSame(2, RoomNight::withoutGlobalScopes()->where('reservation_room_id', $stay->id)->where('room_id', $this->rooms['103']->id)->count());

        $guest = Guest::withoutGlobalScopes()->find($reservation->primary_guest_id);
        $this->assertSame('PASSPORT', $guest->doc_type);
        $this->assertSame('AU', $guest->issuing_country);
        $this->assertNotNull($guest->id_number_hash);

        $log = AuditLog::withoutGlobalScopes()->where('action', 'reservation.checked_in')->where('auditable_id', $reservation->id)->firstOrFail();
        $this->assertSame(['103'], $log->metadata['rooms_assigned']);
        $this->assertTrue($log->metadata['id_recorded']);
        $this->assertStringNotContainsString('7654321', json_encode($log->metadata));
    }

    public function test_missing_id_blocks_check_in_and_changes_nothing_when_required(): void
    {
        $this->requireId();
        $reservation = $this->arrival();
        $stay = $this->roomStay($reservation);

        $this->checkIn($reservation, ['room_assignments' => [$stay->id => $this->rooms['101']->id]])
            ->assertSessionHasErrors('id_number');

        $this->assertSame('confirmed', $reservation->fresh()->status);
        $this->assertNull($stay->fresh()->room_id);
    }

    public function test_an_id_already_on_file_is_enough(): void
    {
        $this->requireId();
        $reservation = $this->arrival($this->rooms['101'], withId: true);

        $this->checkIn($reservation)->assertSessionHasNoErrors();

        $this->assertSame('checked_in', $reservation->fresh()->status);
    }

    public function test_without_the_requirement_the_quick_check_in_still_works(): void
    {
        $reservation = $this->arrival($this->rooms['101']);

        $this->checkIn($reservation)->assertSessionHasNoErrors();

        $this->assertSame('checked_in', $reservation->fresh()->status);
    }

    public function test_only_clean_free_rooms_of_the_booked_type_can_be_assigned(): void
    {
        $reservation = $this->arrival();
        $stay = $this->roomStay($reservation);
        $this->rooms['102']->forceFill(['housekeeping_status' => 'dirty'])->save();
        $this->arrival($this->rooms['103']); // 103 is taken for the same nights

        foreach (['102', '103', '201'] as $number) {
            $this->checkIn($reservation, ['room_assignments' => [$stay->id => $this->rooms[$number]->id]])
                ->assertSessionHasErrors('rooms');
        }

        $this->assertSame('confirmed', $reservation->fresh()->status);
        $this->assertNull($stay->fresh()->room_id);
    }

    public function test_worklist_flags_a_missing_id_when_the_property_requires_one(): void
    {
        $this->withoutVite();
        $this->requireId();
        $reservation = $this->arrival($this->rooms['101']);

        $this->actingAs($this->frontDesk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/front-desk')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('arrivals.0.id', $reservation->id)
                ->where('arrivals.0.ready', false)
                ->where('arrivals.0.blocker', 'missing_id'));
    }

    public function test_owner_turns_the_id_requirement_on_in_settings(): void
    {
        $owner = $this->user('owner');

        $this->actingAs($owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post('/settings/property', [
                '_token' => self::TOKEN,
                'name' => 'Kala Ubud',
                'timezone' => 'Asia/Makassar',
                'currency_code' => 'IDR',
                'night_audit_hour' => 2,
                'require_id_at_check_in' => true,
            ], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertSessionHasNoErrors();

        $this->assertTrue((bool) $this->property->fresh()->require_id_at_check_in);
    }
}

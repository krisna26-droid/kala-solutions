<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Folio;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Booking\InventoryHorizonService;
use App\Services\Booking\ReservationBookingService;
use App\Services\Finance\FolioService;
use App\Services\Operations\MaintenanceService;
use App\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Small things found testing every page: the new booking form only offers rooms free on the
 * picked dates, messages speak the staff language end to end, a refused page tells staff what
 * to do instead of naming a permission code, and finance is not sent to pages it cannot open.
 */
class UiLeftoversTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private RoomType $type;

    /** @var array<string, Room> */
    private array $rooms = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Leftovers', 'slug' => 'kala-left-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Leftovers',
            'code' => 'KLO' . Str::upper(Str::random(3)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->type = RoomType::create([
            'tenant_id' => $this->tenant->id, 'property_id' => $this->property->id,
            'code' => 'GDN', 'name' => 'Garden', 'max_occupancy' => 2, 'base_rate_minor' => 900_000,
        ]);
        foreach (['101', '102', '103'] as $number) {
            $this->rooms[$number] = Room::create(['tenant_id' => $this->tenant->id, 'property_id' => $this->property->id, 'room_type_id' => $this->type->id, 'room_number' => $number]);
        }
        $this->asTenant(fn () => app(InventoryHorizonService::class)->generateHorizonForRoomType($this->type, CarbonImmutable::parse('2026-12-01'), 2));
    }

    private function asTenant(callable $callback): mixed
    {
        return app(TenantContext::class)->runAs($this->tenant, $callback);
    }

    private function as(string $role, string $locale = 'id'): static
    {
        $user = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), $role);

        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id, 'locale' => $locale]);
    }

    public function test_the_new_booking_form_learns_which_rooms_are_taken_on_its_dates(): void
    {
        $this->asTenant(function (): void {
            // 101 is booked 12-12 to 12-14; 102 is out of order on 12-15.
            app(ReservationBookingService::class)->createReservation(
                $this->property,
                Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Ayu', 'last_name' => 'Lestari']),
                CarbonImmutable::parse('2026-12-12'),
                CarbonImmutable::parse('2026-12-14'),
                [['room_type_id' => $this->type->id, 'room_id' => $this->rooms['101']->id]],
            );
            app(MaintenanceService::class)->createTicket($this->rooms['102'], [
                'title' => 'Leak', 'priority' => 'high',
                'blocks_room' => true, 'ooo_start_date' => '2026-12-15', 'ooo_end_date' => '2026-12-16',
            ]);
        });

        $taken = fn (string $in, string $out) => $this->as('front_desk')
            ->getJson("/reservations/taken-rooms?check_in_date={$in}&check_out_date={$out}")->assertOk()->json('room_ids');

        $this->assertSame([$this->rooms['101']->id], $taken('2026-12-13', '2026-12-15'));
        $this->assertSame([$this->rooms['101']->id, $this->rooms['102']->id], $taken('2026-12-10', '2026-12-20'));
        // The departure day is free again.
        $this->assertSame([], $taken('2026-12-14', '2026-12-15'));

        $this->as('front_desk')->getJson('/reservations/taken-rooms?check_in_date=2026-12-14&check_out_date=2026-12-14')->assertStatus(422);
        $this->as('housekeeping')->getJson('/reservations/taken-rooms?check_in_date=2026-12-14&check_out_date=2026-12-15')->assertForbidden();
    }

    public function test_messages_name_the_room_status_and_the_tax_number_rule_in_the_staff_language(): void
    {
        $this->as('housekeeping', 'id')->post("/housekeeping/rooms/{$this->rooms['103']->id}/status", ['status' => 'inspected'])
            ->assertSessionHas('success', 'Kamar 103 sekarang sudah diperiksa.');
        $this->as('housekeeping', 'en')->post("/housekeeping/rooms/{$this->rooms['103']->id}/status", ['status' => 'dirty'])
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'dirty') && ! str_contains($message, 'kotor'));

        $this->as('owner', 'en')->post('/settings/billing-identity', ['legal_name' => 'PT Kala', 'tax_id' => '12.345'])
            ->assertSessionHasErrors(['tax_id' => 'The NPWP must have 15 or 16 digits.']);
        $this->as('owner', 'en')->post('/settings/billing-identity', ['legal_name' => 'PT Kala', 'tax_id' => '12/34'])
            ->assertSessionHasErrors(['tax_id' => 'The NPWP may only contain digits, dots and dashes.']);
    }

    public function test_a_refused_page_says_what_to_do_and_does_not_name_the_permission(): void
    {
        $response = $this->as('housekeeping', 'id')->get('/settings')->assertForbidden();
        $response->assertSee('Tidak ada akses ke halaman ini')
            ->assertSee('Minta owner menambahkan akses')
            ->assertSee('Kembali ke dashboard')
            ->assertDontSee('manage_settings');

        $this->as('housekeeping', 'en')->get('/settings')->assertForbidden()
            ->assertSee('No access to this page')
            ->assertDontSee('manage_settings');
    }

    public function test_finance_goes_back_from_a_folio_to_its_reports_not_to_a_reservation_it_cannot_open(): void
    {
        $this->withoutVite();
        $folio = $this->asTenant(function (): Folio {
            $reservation = app(ReservationBookingService::class)->createReservation(
                $this->property,
                Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Ayu', 'last_name' => 'Lestari']),
                CarbonImmutable::parse('2026-12-10'),
                CarbonImmutable::parse('2026-12-11'),
                [['room_type_id' => $this->type->id]],
            );

            return app(FolioService::class)->getOrCreatePrimaryFolio($reservation);
        });

        $this->as('finance')->get("/folios/{$folio->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can_open_reservation', false));
        $this->as('manager')->get("/folios/{$folio->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can_open_reservation', true));
    }
}

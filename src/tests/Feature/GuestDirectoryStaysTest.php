<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * The guest directory tells the desk, per guest and for this property, how often they stayed,
 * when they last left, whether they are in house and when they come next, counted the same way
 * as the guest profile: as booker or as accompanying guest, never cancelled stays.
 */
class GuestDirectoryStaysTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private Property $other;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Dir', 'slug' => 'kala-dir-' . Str::random(4)]);
        $this->property = $this->property('GDA');
        $this->other = $this->property('GDB');
    }

    private function property(string $prefix): Property
    {
        return Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala ' . $prefix,
            'code' => $prefix . '-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function guest(string $first): Guest
    {
        return app(TenantContext::class)->runAs($this->tenant, fn (): Guest => Guest::create([
            'tenant_id' => $this->tenant->id, 'first_name' => $first, 'last_name' => 'Tamu',
        ]));
    }

    private function stay(Guest $guest, string $status, string $in, string $out, ?Property $property = null, bool $primary = true): void
    {
        $this->sequence++;
        app(TenantContext::class)->runAs($this->tenant, function () use ($guest, $status, $in, $out, $property, $primary): void {
            $holder = $primary ? $guest : Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Holder', 'last_name' => (string) $this->sequence]);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => ($property ?? $this->property)->id,
                'confirmation_code' => sprintf('GD-%04d', $this->sequence),
                'primary_guest_id' => $holder->id,
                'status' => $status,
                'check_in_date' => $in,
                'check_out_date' => $out,
                'currency_code' => 'IDR',
                'estimated_total_minor' => 1_000_000,
                'source' => 'direct',
            ]);
            if (! $primary) {
                ReservationGuest::create(['tenant_id' => $this->tenant->id, 'reservation_id' => $reservation->id, 'guest_id' => $guest->id, 'is_primary' => false]);
            }
        });
    }

    private function directory(string $search)
    {
        $desk = $this->grantRole(User::factory()->create(['tenant_id' => $this->tenant->id]), 'front_desk');

        return $this->actingAs($desk)
            ->withSession(['active_property_id' => $this->property->id])
            ->get('/guests?search=' . urlencode($search))
            ->assertOk();
    }

    public function test_each_guest_carries_their_stays_at_this_property(): void
    {
        $ayu = $this->guest('Ayu');
        $this->stay($ayu, 'checked_out', '2026-11-01', '2026-11-03');
        $this->stay($ayu, 'checked_out', '2026-12-01', '2026-12-04');
        $this->stay($ayu, 'cancelled', '2026-12-20', '2026-12-22');
        $this->stay($ayu, 'checked_out', '2026-12-05', '2026-12-08', $this->other);

        $budi = $this->guest('Budi');
        $this->stay($budi, 'checked_in', '2026-12-09', '2026-12-12');

        $citra = $this->guest('Citra');
        $this->stay($citra, 'checked_out', '2026-11-05', '2026-11-07', null, false);
        $this->stay($citra, 'confirmed', '2026-12-24', '2026-12-26');
        $this->stay($citra, 'confirmed', '2026-12-15', '2026-12-17');
        $this->stay($citra, 'no_show', '2026-12-02', '2026-12-04');

        $this->guest('Dewa');

        $this->directory('Ayu')->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Guests/Index')
            ->where('guests.0.first_name', 'Ayu')
            ->where('guests.0.stays', ['completed' => 2, 'last_departure' => '2026-12-04', 'in_house' => false, 'next_arrival' => null]));

        $this->directory('Budi')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('guests.0.stays', ['completed' => 0, 'last_departure' => null, 'in_house' => true, 'next_arrival' => null]));

        $this->directory('Citra')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('guests.0.stays', ['completed' => 1, 'last_departure' => '2026-11-07', 'in_house' => false, 'next_arrival' => '2026-12-15']));

        $this->directory('Dewa')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('guests.0.stays', ['completed' => 0, 'last_departure' => null, 'in_house' => false, 'next_arrival' => null]));
    }

    public function test_the_apoa_form_starts_on_the_business_date(): void
    {
        // A date field only takes YYYY-MM-DD; a date-time left the report date empty.
        $this->directory('')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('businessDate', '2026-12-10'));
    }
}

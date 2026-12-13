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
use App\Services\Compliance\GuestComplianceService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C5.3a: the staff booking form can book a returning guest on their existing profile instead of
 * creating a new one every time, so stays, spend and the blacklist warning follow the guest.
 */
class ReservationExistingGuestTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private Room $room;

    private User $frontDesk;

    protected function setUp(): void
    {
        parent::setUp();
        Event::fake([TapeChartUpdated::class]);

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Returning', 'slug' => 'kala-rg-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Ubud',
            'code' => 'RG' . Str::upper(Str::random(3)),
            'timezone' => 'Asia/Makassar',
            'current_business_date' => '2026-12-05',
        ]);
        $type = RoomType::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'code' => 'VIL',
            'name' => 'Villa',
            'max_occupancy' => 2,
            'base_rate_minor' => 1_500_000,
        ]);
        $this->room = Room::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'room_type_id' => $type->id,
            'room_number' => 'V1',
            'is_active' => true,
        ]);
        // The 10th is free; the 11th is already sold to a booking without a room.
        foreach (['2026-12-10' => 0, '2026-12-11' => 1] as $date => $booked) {
            RoomTypeDailyInventory::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'room_type_id' => $type->id,
                'stay_date' => $date,
                'total_rooms' => 1,
                'ooo_rooms' => 0,
                'booked_count' => $booked,
            ]);
        }

        $this->frontDesk = $this->staff('front_desk');
    }

    private function staff(string $role, ?Tenant $tenant = null): User
    {
        return $this->grantRole(User::factory()->create(['tenant_id' => ($tenant ?? $this->tenant)->id]), $role);
    }

    private function guest(array $attributes, ?Tenant $tenant = null): Guest
    {
        $tenant ??= $this->tenant;

        // forceFill: the flags are not mass assignable.
        return app(TenantContext::class)->runAs($tenant, function () use ($attributes, $tenant): Guest {
            $guest = (new Guest)->forceFill($attributes + ['tenant_id' => $tenant->id]);
            $guest->save();

            return $guest;
        });
    }

    private function as(User $user)
    {
        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    private function lookup(string $q, ?User $as = null)
    {
        return $this->as($as ?? $this->frontDesk)->getJson('/reservations/guest-lookup?q=' . urlencode($q));
    }

    private function book(array $payload, string $checkOut = '2026-12-11')
    {
        return $this->as($this->frontDesk)->post('/reservations', $payload + [
            'room_id' => $this->room->id,
            'check_in_date' => '2026-12-10',
            'check_out_date' => $checkOut,
        ]);
    }

    private function guestCount(): int
    {
        return Guest::withoutGlobalScopes()->where('tenant_id', $this->tenant->id)->count();
    }

    public function test_the_form_finds_returning_guests_with_their_flags_but_never_an_id_number(): void
    {
        $liam = $this->guest([
            'first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'liam@example.com', 'phone' => '+61400111222',
            'doc_type' => 'PASSPORT', 'issuing_country' => 'AU', 'id_number_encrypted' => 'PA998877',
            'is_vip' => true, 'is_blacklisted' => true, 'blacklist_reason' => 'Tagihan tidak dibayar',
        ]);
        $this->guest(['first_name' => 'Liam', 'last_name' => 'Hartono']);
        $erased = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'old@example.com']);
        app(TenantContext::class)->runAs($this->tenant, fn () => app(GuestComplianceService::class)->anonymizeGuestPii($erased));
        $other = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'other-' . Str::random(4)]);
        $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor'], $other);

        $response = $this->lookup('liam connor')->assertOk()
            ->assertJsonCount(1, 'guests')
            ->assertJsonPath('guests.0.id', $liam->id)
            ->assertJsonPath('guests.0.full_name', 'Liam Connor')
            ->assertJsonPath('guests.0.email', 'liam@example.com')
            ->assertJsonPath('guests.0.is_vip', true)
            ->assertJsonPath('guests.0.is_blacklisted', true)
            ->assertJsonPath('guests.0.blacklist_reason', 'Tagihan tidak dibayar');
        $this->assertStringNotContainsString('PA998877', $response->getContent());
        $this->assertArrayNotHasKey('id_number', $response->json('guests.0'));
        $this->assertArrayNotHasKey('id_number_encrypted', $response->json('guests.0'));

        $this->lookup('Liam')->assertOk()->assertJsonCount(2, 'guests');
        $this->lookup('+61400111')->assertOk()->assertJsonCount(1, 'guests');
        // One letter is not a search.
        $this->lookup('L')->assertOk()->assertJsonCount(0, 'guests');

        for ($i = 0; $i < 12; $i++) {
            $this->guest(['first_name' => 'Walk', 'last_name' => "In {$i}"]);
        }
        $this->lookup('walk')->assertOk()->assertJsonCount(10, 'guests');

        $this->lookup('liam', $this->staff('housekeeping'))->assertForbidden();
    }

    public function test_booking_a_returning_guest_uses_their_profile(): void
    {
        $liam = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'liam@example.com']);
        $before = $this->guestCount();

        // Name fields typed in the form do not overwrite the chosen profile.
        $this->book(['guest_id' => $liam->id, 'first_name' => 'Someone', 'last_name' => 'Else'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $reservation = Reservation::withoutGlobalScopes()->where('property_id', $this->property->id)->sole();
        $this->assertSame($liam->id, (int) $reservation->primary_guest_id);
        $this->assertSame($before, $this->guestCount());
        $fresh = Guest::withoutGlobalScopes()->findOrFail($liam->id);
        $this->assertSame('Liam', $fresh->first_name);
        $this->assertSame('Connor', $fresh->last_name);
    }

    public function test_a_failed_booking_keeps_the_returning_guest(): void
    {
        $liam = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor']);

        $this->book(['guest_id' => $liam->id], '2026-12-12')->assertSessionHasErrors('booking');

        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
        $this->assertNotNull(Guest::withoutGlobalScopes()->find($liam->id));
    }

    public function test_only_a_live_guest_of_this_tenant_can_be_chosen(): void
    {
        $other = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'other-' . Str::random(4)]);
        $foreign = $this->guest(['first_name' => 'Foreign', 'last_name' => 'Guest'], $other);
        $erased = $this->guest(['first_name' => 'Gone', 'last_name' => 'Guest']);
        app(TenantContext::class)->runAs($this->tenant, fn () => app(GuestComplianceService::class)->anonymizeGuestPii($erased));
        $before = $this->guestCount();

        $this->book(['guest_id' => $foreign->id])->assertSessionHasErrors('guest_id');
        $this->book(['guest_id' => $erased->id])->assertSessionHasErrors('guest_id');
        $this->assertSame(0, Reservation::withoutGlobalScopes()->count());
        $this->assertSame($before, $this->guestCount());

        // Without a chosen guest the form still needs a name and creates a new profile.
        $this->book([])->assertSessionHasErrors(['first_name', 'last_name']);
        $this->book(['first_name' => 'Ayu', 'last_name' => 'Lestari'])->assertSessionHasNoErrors();
        $this->assertSame($before + 1, $this->guestCount());
    }
}

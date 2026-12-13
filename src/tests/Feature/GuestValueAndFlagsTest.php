<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Folio;
use App\Models\FolioEntry;
use App\Models\Guest;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationGuest;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Compliance\GuestComplianceService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C5.2: what a guest is worth to this property (stays, nights, spend) and the flags staff keep
 * on a guest: VIP, preferences, and a blacklist that warns at the desk without blocking anything.
 */
class GuestValueAndFlagsTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private User $frontDesk;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Value', 'slug' => 'kala-gv-' . Str::random(4)]);
        $this->property = $this->property('GVA');
        $this->frontDesk = $this->staff('front_desk');
        $this->manager = $this->staff('manager');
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

    private function staff(string $role, ?Tenant $tenant = null): User
    {
        return $this->grantRole(User::factory()->create(['tenant_id' => ($tenant ?? $this->tenant)->id]), $role);
    }

    private function asTenant(callable $callback, ?Tenant $tenant = null): mixed
    {
        return app(TenantContext::class)->runAs($tenant ?? $this->tenant, $callback);
    }

    private function guest(array $attributes = [], ?Tenant $tenant = null): Guest
    {
        $tenant ??= $this->tenant;

        return $this->asTenant(fn (): Guest => Guest::create($attributes + [
            'tenant_id' => $tenant->id,
            'first_name' => 'Guest',
            'last_name' => Str::random(6),
        ]), $tenant);
    }

    /**
     * A stay with one folio holding the given charges and payments (minor units, payments negative).
     *
     * @param  array<int, array{0: string, 1: int}>  $entries  [entry_type, amount_minor]
     */
    private function stay(Guest $guest, string $code, string $status, string $in, string $out, array $entries = [], ?Property $property = null, bool $primary = true): Reservation
    {
        $property ??= $this->property;

        return $this->asTenant(function () use ($guest, $code, $status, $in, $out, $entries, $property, $primary): Reservation {
            $holder = $primary ? $guest : Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Holder', 'last_name' => $code]);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $property->id,
                'confirmation_code' => $code,
                'primary_guest_id' => $holder->id,
                'status' => $status,
                'check_in_date' => $in,
                'check_out_date' => $out,
                'currency_code' => 'IDR',
                'estimated_total_minor' => 0,
                'source' => 'direct',
            ]);
            if (! $primary) {
                ReservationGuest::create(['tenant_id' => $this->tenant->id, 'reservation_id' => $reservation->id, 'guest_id' => $guest->id, 'is_primary' => false]);
            }
            $folio = Folio::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $property->id,
                'reservation_id' => $reservation->id,
                'folio_number' => 'F-' . $code,
                'currency_code' => 'IDR',
                'status' => 'open',
            ]);
            foreach ($entries as [$type, $amount]) {
                FolioEntry::create([
                    'tenant_id' => $this->tenant->id,
                    'property_id' => $property->id,
                    'folio_id' => $folio->id,
                    'business_date' => $in,
                    'entry_type' => $type,
                    'description' => $type,
                    'amount_minor' => $amount,
                    'currency_code' => 'IDR',
                ]);
            }

            return $reservation;
        });
    }

    private function as(User $user)
    {
        return $this->actingAs($user)->withSession(['active_property_id' => $this->property->id]);
    }

    private function flag(Guest $guest, array $payload, ?User $as = null)
    {
        return $this->as($as ?? $this->frontDesk)->post("/guests/{$guest->id}/flags", $payload);
    }

    private function fresh(Guest $guest): Guest
    {
        return Guest::withoutGlobalScopes()->findOrFail($guest->id);
    }

    public function test_the_profile_sums_stays_nights_and_spend_at_this_property(): void
    {
        $guest = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor']);

        // Stayed two nights and paid: room, an add-on, its payment.
        $this->stay($guest, 'GV-A', 'checked_out', '2026-11-01', '2026-11-03', [['room_charge', 1_000_000], ['addon', 100_000], ['payment_edc', -1_100_000]]);
        // In house for three nights, one night posted so far.
        $this->stay($guest, 'GV-B', 'checked_in', '2026-12-08', '2026-12-11', [['room_charge', 500_000]]);
        // Cancelled with a fee: the fee is spend, the nights are not.
        $this->stay($guest, 'GV-C', 'cancelled', '2026-12-20', '2026-12-22', [['addon', 200_000]]);
        // Accompanied someone else for two nights: the nights count, the bill is the booker's.
        $this->stay($guest, 'GV-D', 'checked_out', '2026-11-20', '2026-11-22', [['room_charge', 900_000]], primary: false);
        // Another property of the same group is not this property's business.
        $this->stay($guest, 'GV-E', 'checked_out', '2026-10-01', '2026-10-05', [['room_charge', 4_000_000]], $this->property('GVB'));

        $this->as($this->frontDesk)->get("/guests/{$guest->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Guests/Show')
                ->where('summary.completed_stays', 2)
                ->where('summary.nights', 7)
                ->where('summary.last_departure', '2026-11-22')
                ->has('summary.spend', 1)
                ->where('summary.spend.0.currency_code', 'IDR')
                ->where('summary.spend.0.charges_minor', 1_800_000)
                ->where('summary.spend.0.paid_minor', 1_100_000));
    }

    public function test_front_desk_marks_a_vip_and_keeps_preferences(): void
    {
        $guest = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor']);

        $this->flag($guest, ['is_vip' => true, 'preferences' => 'Lantai atas, bantal tambahan, tanpa kacang', 'is_blacklisted' => false])
            ->assertSessionHasNoErrors()->assertSessionHas('success');

        $fresh = $this->fresh($guest);
        $this->assertTrue((bool) $fresh->is_vip);
        $this->assertSame('Lantai atas, bantal tambahan, tanpa kacang', $fresh->preferences);
        $this->assertFalse((bool) $fresh->is_blacklisted);

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'guest.flags_updated')->sole();
        $this->assertSame($guest->id, (int) $audit->auditable_id);
        $this->assertEqualsCanonicalizing(['is_vip', 'preferences'], $audit->metadata['fields']);
        $this->assertStringNotContainsString('kacang', json_encode($audit->metadata));

        // The profile and the directory show it.
        $this->as($this->frontDesk)->get("/guests/{$guest->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('guest.is_vip', true)
                ->where('guest.preferences', 'Lantai atas, bantal tambahan, tanpa kacang')
                ->where('can_blacklist', false));
        $this->as($this->frontDesk)->get('/guests')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('guests.0.is_vip', true)->where('guests.0.is_blacklisted', false));

        $this->flag($guest, ['is_vip' => true, 'preferences' => str_repeat('x', 1001), 'is_blacklisted' => false])->assertSessionHasErrors('preferences');
    }

    public function test_only_owners_and_managers_blacklist_and_a_reason_is_required(): void
    {
        $guest = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor']);

        // Front desk cannot put a guest on the blacklist.
        $this->flag($guest, ['is_vip' => false, 'is_blacklisted' => true, 'blacklist_reason' => 'Merusak kamar'])->assertForbidden();
        $this->assertFalse((bool) $this->fresh($guest)->is_blacklisted);

        // A manager can, with a reason.
        $this->flag($guest, ['is_vip' => false, 'is_blacklisted' => true], $this->manager)->assertSessionHasErrors('blacklist_reason');
        $this->flag($guest, ['is_vip' => false, 'is_blacklisted' => true, 'blacklist_reason' => 'Merusak kamar 204, tagihan tidak dibayar'], $this->manager)
            ->assertSessionHasNoErrors();
        $fresh = $this->fresh($guest);
        $this->assertTrue((bool) $fresh->is_blacklisted);
        $this->assertSame('Merusak kamar 204, tagihan tidak dibayar', $fresh->blacklist_reason);
        $audit = AuditLog::withoutGlobalScopes()->where('action', 'guest.flags_updated')->latest('id')->first();
        $this->assertTrue($audit->metadata['is_blacklisted']);
        $this->assertStringNotContainsString('Merusak', json_encode($audit->metadata));

        // Front desk can still edit preferences of a blacklisted guest, as long as the blacklist stays as it is.
        $this->flag($guest, ['is_vip' => false, 'preferences' => 'Tidak boleh minibar', 'is_blacklisted' => true, 'blacklist_reason' => 'Merusak kamar 204, tagihan tidak dibayar'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Tidak boleh minibar', $this->fresh($guest)->preferences);

        // ...but cannot lift it or change its reason.
        $this->flag($guest, ['is_vip' => false, 'is_blacklisted' => false])->assertForbidden();
        $this->flag($guest, ['is_vip' => false, 'is_blacklisted' => true, 'blacklist_reason' => 'Salah paham'])->assertForbidden();
        $this->assertTrue((bool) $this->fresh($guest)->is_blacklisted);

        // Lifting it clears the reason.
        $this->flag($guest, ['is_vip' => false, 'is_blacklisted' => false, 'blacklist_reason' => 'ignored'], $this->manager)->assertSessionHasNoErrors();
        $this->assertFalse((bool) $this->fresh($guest)->is_blacklisted);
        $this->assertNull($this->fresh($guest)->blacklist_reason);

        $this->as($this->manager)->get("/guests/{$guest->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can_blacklist', true));
    }

    public function test_the_desk_is_warned_on_the_reservation_and_at_check_in(): void
    {
        $guest = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor']);
        $this->asTenant(function () use ($guest): void {
            $model = Guest::query()->findOrFail($guest->id);
            $model->forceFill(['is_vip' => true, 'is_blacklisted' => true, 'blacklist_reason' => 'Tagihan tidak dibayar', 'preferences' => 'Lantai atas'])->save();
        });
        $reservation = $this->stay($guest, 'GV-W', 'confirmed', '2026-12-10', '2026-12-12');

        $this->as($this->frontDesk)->get("/reservations/{$reservation->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('guest.is_vip', true)
                ->where('guest.is_blacklisted', true)
                ->where('guest.blacklist_reason', 'Tagihan tidak dibayar')
                ->where('guest.preferences', 'Lantai atas'));

        $this->as($this->frontDesk)->get("/reservations/{$reservation->id}/check-in")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('FrontDesk/CheckIn')
                ->where('guest.is_vip', true)
                ->where('guest.is_blacklisted', true)
                ->where('guest.blacklist_reason', 'Tagihan tidak dibayar')
                ->where('guest.preferences', 'Lantai atas'));
    }

    public function test_erasure_clears_the_notes_and_foreign_or_unauthorised_requests_are_refused(): void
    {
        $guest = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor']);
        $this->flag($guest, ['is_vip' => true, 'preferences' => 'Alergi kacang', 'is_blacklisted' => true, 'blacklist_reason' => 'Merusak kamar'], $this->manager)
            ->assertSessionHasNoErrors();

        $this->asTenant(fn () => app(GuestComplianceService::class)->anonymizeGuestPii($guest));
        $fresh = $this->fresh($guest);
        $this->assertNull($fresh->preferences);
        $this->assertNull($fresh->blacklist_reason);

        // An erased guest takes no new notes.
        $this->flag($guest, ['is_vip' => true, 'preferences' => 'Baru', 'is_blacklisted' => false], $this->manager)->assertSessionHasErrors('guest');
        $this->assertNull($this->fresh($guest)->preferences);

        $other = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'other-' . Str::random(4)]);
        $foreign = $this->guest(['first_name' => 'Foreign', 'last_name' => 'Guest'], $other);
        $this->flag($foreign, ['is_vip' => true, 'is_blacklisted' => false], $this->manager)->assertNotFound();
        $this->assertFalse((bool) $this->fresh($foreign)->is_vip);

        $target = $this->guest(['first_name' => 'Ayu', 'last_name' => 'Lestari']);
        foreach (['housekeeping', 'finance'] as $role) {
            $this->flag($target, ['is_vip' => true, 'is_blacklisted' => false], $this->staff($role))->assertForbidden();
        }
        $this->assertFalse((bool) $this->fresh($target)->is_vip);
    }
}

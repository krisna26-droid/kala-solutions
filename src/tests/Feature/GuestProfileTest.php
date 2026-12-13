<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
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
 * C5.1: find a guest, open the profile with the stays at this property, and correct the
 * details. The identity number never reaches the browser and the audit names fields only.
 */
class GuestProfileTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Guests', 'slug' => 'kala-gp-' . Str::random(4)]);
        $this->property = $this->property('GPA');
        $this->staff = $this->staff('front_desk');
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

    private function stay(Guest $guest, string $code, ?Property $property = null, bool $primary = true): Reservation
    {
        $property ??= $this->property;

        return $this->asTenant(function () use ($guest, $code, $property, $primary): Reservation {
            $holder = $primary ? $guest : Guest::create(['tenant_id' => $this->tenant->id, 'first_name' => 'Holder', 'last_name' => $code]);
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $property->id,
                'confirmation_code' => $code,
                'primary_guest_id' => $holder->id,
                'status' => 'confirmed',
                'check_in_date' => '2026-12-12',
                'check_out_date' => '2026-12-14',
                'currency_code' => 'IDR',
                'estimated_total_minor' => 2_000_000,
                'source' => 'direct',
            ]);
            if (! $primary) {
                ReservationGuest::create(['tenant_id' => $this->tenant->id, 'reservation_id' => $reservation->id, 'guest_id' => $guest->id, 'is_primary' => false]);
            }

            return $reservation;
        });
    }

    private function get_(string $uri, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->staff)
            ->withSession(['active_property_id' => $this->property->id])
            ->get($uri);
    }

    private function update(Guest $guest, array $payload, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->staff)
            ->withSession(['active_property_id' => $this->property->id])
            ->post("/guests/{$guest->id}", $payload);
    }

    private function fresh(Guest $guest): Guest
    {
        return Guest::withoutGlobalScopes()->findOrFail($guest->id);
    }

    public function test_the_directory_searches_every_word_and_is_paged(): void
    {
        $liam = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'liam@example.com', 'phone' => '+61400111222']);
        $this->guest(['first_name' => 'Liam', 'last_name' => 'Hartono']);
        $this->guest(['first_name' => 'Sarah', 'last_name' => 'Connor']);
        for ($i = 0; $i < 27; $i++) {
            $this->guest(['first_name' => 'Walk', 'last_name' => "In {$i}"]);
        }

        // A full name finds the one guest whose first and last name match.
        $this->get_('/guests?search=' . urlencode('Liam Connor'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Guests/Index')
                ->has('guests', 1)
                ->where('guests.0.id', $liam->id)
                ->where('pagination.total', 1));

        // Email and phone still match.
        $this->get_('/guests?search=' . urlencode('61400111'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('guests', 1)->where('guests.0.id', $liam->id));

        // A percent sign is a character, not a wildcard.
        $this->get_('/guests?search=' . urlencode('%'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->has('guests', 0)->where('pagination.total', 0));

        // Thirty guests come back 25 per page, newest first.
        $this->get_('/guests')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('guests', 25)
                ->where('pagination.current_page', 1)
                ->where('pagination.last_page', 2)
                ->where('pagination.total', 30));
        $this->get_('/guests?page=2')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('guests', 5)
                ->where('pagination.current_page', 2)
                ->where('guests.4.id', $liam->id));
    }

    public function test_the_profile_shows_details_and_stays_here_but_never_the_id_number(): void
    {
        $guest = $this->guest([
            'first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'liam@example.com', 'phone' => '+61400111222',
            'doc_type' => 'PASSPORT', 'issuing_country' => 'AU', 'id_number_encrypted' => 'PA998877',
        ]);
        $this->stay($guest, 'GP-HOLDER');
        $this->stay($guest, 'GP-COMPANION', primary: false);
        $this->stay($guest, 'GP-ELSEWHERE', $this->property('GPB'));

        $response = $this->get_("/guests/{$guest->id}")->assertOk();
        $response->assertDontSee('PA998877');
        $response->assertInertia(fn (AssertableInertia $page) => $page
            ->component('Guests/Show')
            ->where('guest.id', $guest->id)
            ->where('guest.first_name', 'Liam')
            ->where('guest.email', 'liam@example.com')
            ->where('guest.doc_type', 'PASSPORT')
            ->where('guest.issuing_country', 'AU')
            ->where('guest.has_id_number', true)
            ->where('guest.is_anonymized', false)
            ->missing('guest.id_number')
            ->missing('guest.id_number_encrypted')
            ->has('stays', 2)
            ->where('stays', fn ($stays) => collect($stays)->pluck('confirmation_code')->sort()->values()->all() === ['GP-COMPANION', 'GP-HOLDER'])
            ->where('stays', fn ($stays) => collect($stays)->firstWhere('confirmation_code', 'GP-COMPANION')['is_primary'] === false)
            ->where('can_edit', true));
    }

    public function test_staff_correct_the_details_and_the_audit_names_fields_only(): void
    {
        $guest = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'old@example.com']);

        $this->update($guest, [
            'first_name' => 'Liam',
            'last_name' => 'Connor',
            'email' => 'liam.connor@example.com',
            'phone' => '+61 400 111 222',
            'nationality_code' => 'au',
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $fresh = $this->fresh($guest);
        $this->assertSame('liam.connor@example.com', $fresh->email);
        $this->assertSame('+61 400 111 222', $fresh->phone);
        $this->assertSame('AU', $fresh->nationality_code);

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'guest.updated')->sole();
        $this->assertSame(Guest::class, $audit->auditable_type);
        $this->assertSame($guest->id, (int) $audit->auditable_id);
        $this->assertSame($this->staff->id, (int) $audit->actor_id);
        $this->assertEqualsCanonicalizing(['email', 'phone', 'nationality_code'], $audit->metadata['fields']);
        $this->assertStringNotContainsString('liam.connor@example.com', json_encode($audit->metadata));

        // Sending the same details again changes and audits nothing.
        $this->update($guest, [
            'first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'liam.connor@example.com',
            'phone' => '+61 400 111 222', 'nationality_code' => 'AU',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'guest.updated')->count());
    }

    public function test_the_id_number_is_kept_unless_replaced(): void
    {
        $guest = $this->guest(['doc_type' => 'PASSPORT', 'issuing_country' => 'AU', 'id_number_encrypted' => 'PA998877']);
        $hash = $this->fresh($guest)->id_number_hash;
        $this->assertNotNull($hash);

        // Editing other details leaves the number and its lookup hash alone.
        $this->update($guest, ['first_name' => 'Liam', 'last_name' => 'Connor', 'doc_type' => 'PASSPORT', 'issuing_country' => 'AU'])
            ->assertSessionHasNoErrors();
        $this->assertSame('PA998877', $this->fresh($guest)->id_number_encrypted);
        $this->assertSame($hash, $this->fresh($guest)->id_number_hash);

        // A new number replaces it, and the audit says so without the number.
        $this->update($guest, ['first_name' => 'Liam', 'last_name' => 'Connor', 'doc_type' => 'PASSPORT', 'issuing_country' => 'AU', 'id_number' => 'PB112233'])
            ->assertSessionHasNoErrors();
        $this->assertSame('PB112233', $this->fresh($guest)->id_number_encrypted);
        $this->assertNotSame($hash, $this->fresh($guest)->id_number_hash);
        $last = AuditLog::withoutGlobalScopes()->where('action', 'guest.updated')->latest('id')->first();
        $this->assertContains('id_number', $last->metadata['fields']);
        $this->assertStringNotContainsString('PB112233', json_encode($last->metadata));

        // A number on file needs its document type and issuing country.
        $this->update($guest, ['first_name' => 'Liam', 'last_name' => 'Connor', 'doc_type' => '', 'issuing_country' => 'AU'])
            ->assertSessionHasErrors('doc_type');
        $this->update($guest, ['first_name' => 'Liam', 'last_name' => 'Connor', 'doc_type' => 'PASSPORT', 'issuing_country' => ''])
            ->assertSessionHasErrors('issuing_country');
        $this->assertSame('PASSPORT', $this->fresh($guest)->doc_type);

        // Other bad input is refused.
        $this->update($guest, ['first_name' => '', 'last_name' => 'Connor'])->assertSessionHasErrors('first_name');
        $this->update($guest, ['first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'not-an-email'])->assertSessionHasErrors('email');
        $this->update($guest, ['first_name' => 'Liam', 'last_name' => 'Connor', 'doc_type' => 'SIM', 'issuing_country' => 'AU'])->assertSessionHasErrors('doc_type');
        $this->update($guest, ['first_name' => 'Liam', 'last_name' => 'Connor', 'nationality_code' => 'AUS'])->assertSessionHasErrors('nationality_code');
    }

    public function test_an_anonymized_guest_cannot_be_edited(): void
    {
        $guest = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'liam@example.com']);
        $this->asTenant(fn () => app(GuestComplianceService::class)->anonymizeGuestPii($guest));

        $this->update($guest, ['first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'liam@example.com'])
            ->assertSessionHasErrors('guest');
        $this->assertSame('ANONYMIZED', $this->fresh($guest)->first_name);
        $this->assertNull($this->fresh($guest)->email);

        $this->get_("/guests/{$guest->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('guest.is_anonymized', true)->where('can_edit', false));
    }

    public function test_guests_of_another_tenant_are_not_found_and_roles_are_enforced(): void
    {
        $otherTenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'other-' . Str::random(4)]);
        $foreign = $this->guest(['first_name' => 'Foreign', 'last_name' => 'Guest'], $otherTenant);
        $guest = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor']);

        $this->get_("/guests/{$foreign->id}")->assertNotFound();
        $this->update($foreign, ['first_name' => 'Hacked', 'last_name' => 'Name'])->assertNotFound();
        $this->assertSame('Foreign', $this->fresh($foreign)->first_name);

        foreach (['housekeeping', 'finance'] as $role) {
            $user = $this->staff($role);
            $this->get_("/guests/{$guest->id}", $user)->assertForbidden();
            $this->update($guest, ['first_name' => 'Nope', 'last_name' => 'Nope'], $user)->assertForbidden();
        }
        $this->assertSame('Liam', $this->fresh($guest)->first_name);

        $this->get_("/guests/{$guest->id}", $this->staff('manager'))->assertOk();
    }
}

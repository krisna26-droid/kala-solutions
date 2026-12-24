<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\GuestDocument;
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
 * C5.3b: an owner or manager folds a duplicate guest profile into the one being kept. Stays,
 * accompanying-guest rows and identity documents move over, blanks are filled, nothing that warns
 * staff is lost, and the duplicate is removed. It cannot be undone, so it is checked carefully.
 */
class GuestMergeTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private Tenant $tenant;

    private Property $property;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Merge', 'slug' => 'kala-mg-' . Str::random(4)]);
        $this->property = Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Canggu',
            'code' => 'MG-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
        $this->manager = $this->staff('manager');
    }

    private function staff(string $role, ?Tenant $tenant = null): User
    {
        return $this->grantRole(User::factory()->create(['tenant_id' => ($tenant ?? $this->tenant)->id]), $role);
    }

    private function asTenant(callable $callback, ?Tenant $tenant = null): mixed
    {
        return app(TenantContext::class)->runAs($tenant ?? $this->tenant, $callback);
    }

    private function guest(array $attributes, ?Tenant $tenant = null): Guest
    {
        $tenant ??= $this->tenant;

        return $this->asTenant(function () use ($attributes, $tenant): Guest {
            $guest = (new Guest)->forceFill($attributes + ['tenant_id' => $tenant->id]);
            $guest->save();

            return $guest;
        }, $tenant);
    }

    private function reservation(Guest $primary, string $code, array $companions = []): Reservation
    {
        return $this->asTenant(function () use ($primary, $code, $companions): Reservation {
            $reservation = Reservation::create([
                'tenant_id' => $this->tenant->id,
                'property_id' => $this->property->id,
                'confirmation_code' => $code,
                'primary_guest_id' => $primary->id,
                'status' => 'checked_out',
                'check_in_date' => '2026-11-01',
                'check_out_date' => '2026-11-03',
                'currency_code' => 'IDR',
                'estimated_total_minor' => 0,
                'source' => 'direct',
            ]);
            ReservationGuest::create(['tenant_id' => $this->tenant->id, 'reservation_id' => $reservation->id, 'guest_id' => $primary->id, 'is_primary' => true]);
            foreach ($companions as $companion) {
                ReservationGuest::create(['tenant_id' => $this->tenant->id, 'reservation_id' => $reservation->id, 'guest_id' => $companion->id, 'is_primary' => false]);
            }

            return $reservation;
        });
    }

    private function document(Guest $guest): GuestDocument
    {
        return $this->asTenant(fn (): GuestDocument => GuestDocument::create([
            'tenant_id' => $this->tenant->id,
            'property_id' => $this->property->id,
            'guest_id' => $guest->id,
            'document_type' => 'PASSPORT',
            'storage_path' => 'guest-docs/test.bin',
            'sha256_hash' => str_repeat('a', 64),
            'expires_at' => now()->addDays(30),
        ]));
    }

    private function merge(Guest $keep, int $duplicateId, ?User $as = null)
    {
        return $this->actingAs($as ?? $this->manager)
            ->withSession(['active_property_id' => $this->property->id])
            ->post("/guests/{$keep->id}/merge", ['duplicate_id' => $duplicateId]);
    }

    private function fresh(Guest $guest): ?Guest
    {
        return Guest::withoutGlobalScopes()->find($guest->id);
    }

    private function rowsOf(Reservation $reservation)
    {
        return ReservationGuest::withoutGlobalScopes()->where('reservation_id', $reservation->id)->orderBy('id')->get();
    }

    public function test_a_duplicate_is_folded_into_the_kept_profile(): void
    {
        $keep = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'liam@example.com']);
        $duplicate = $this->guest([
            'first_name' => 'Liam', 'last_name' => 'Connor', 'phone' => '+61400111222', 'nationality_code' => 'AU',
            'doc_type' => 'PASSPORT', 'issuing_country' => 'AU', 'id_number_encrypted' => 'PA998877',
            'is_vip' => true, 'preferences' => 'Lantai atas',
        ]);
        $holder = $this->guest(['first_name' => 'Sarah', 'last_name' => 'Connor']);

        $booked = $this->reservation($duplicate, 'MG-1');                    // the duplicate booked
        $shared = $this->reservation($keep, 'MG-2', [$duplicate]);           // both on one stay
        $tagAlong = $this->reservation($holder, 'MG-3', [$duplicate]);       // the duplicate came along
        $document = $this->document($duplicate);

        $this->merge($keep, $duplicate->id)->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertNull($this->fresh($duplicate));

        $this->assertSame($keep->id, (int) Reservation::withoutGlobalScopes()->findOrFail($booked->id)->primary_guest_id);
        $this->assertSame([$keep->id], $this->rowsOf($booked)->pluck('guest_id')->map(fn ($id) => (int) $id)->all());
        $this->assertTrue((bool) $this->rowsOf($booked)->first()->is_primary);

        // On the shared stay the guest appears once, still as the booker.
        $this->assertSame([$keep->id], $this->rowsOf($shared)->pluck('guest_id')->map(fn ($id) => (int) $id)->all());
        $this->assertTrue((bool) $this->rowsOf($shared)->first()->is_primary);

        $this->assertSame([$holder->id, $keep->id], $this->rowsOf($tagAlong)->pluck('guest_id')->map(fn ($id) => (int) $id)->all());
        $this->assertSame($keep->id, (int) GuestDocument::withoutGlobalScopes()->findOrFail($document->id)->guest_id);

        // Blanks are filled from the duplicate; what the kept profile had stays.
        $kept = $this->fresh($keep);
        $this->assertSame('liam@example.com', $kept->email);
        $this->assertSame('+61400111222', $kept->phone);
        $this->assertSame('AU', $kept->nationality_code);
        $this->assertSame('PASSPORT', $kept->doc_type);
        $this->assertSame('PA998877', $kept->id_number_encrypted);
        $this->assertNotNull($kept->id_number_hash);
        $this->assertTrue((bool) $kept->is_vip);
        $this->assertSame('Lantai atas', $kept->preferences);

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'guest.merged')->sole();
        $this->assertSame($keep->id, (int) $audit->auditable_id);
        $this->assertSame($duplicate->id, (int) $audit->metadata['merged_guest_id']);
        $this->assertSame(1, $audit->metadata['reservations_moved']);
        $this->assertSame(1, $audit->metadata['documents_moved']);
        $this->assertStringNotContainsString('PA998877', json_encode($audit->metadata));
        $this->assertStringNotContainsString('+61400111222', json_encode($audit->metadata));
    }

    public function test_nothing_that_warns_staff_is_lost(): void
    {
        $keep = $this->guest([
            'first_name' => 'Liam', 'last_name' => 'Connor', 'preferences' => 'Bantal tambahan',
            'doc_type' => 'PASSPORT', 'issuing_country' => 'AU', 'id_number_encrypted' => 'PA111111',
        ]);
        $duplicate = $this->guest([
            'first_name' => 'L.', 'last_name' => 'Connor', 'preferences' => 'Alergi kacang',
            'is_blacklisted' => true, 'blacklist_reason' => 'Tagihan tidak dibayar',
            'doc_type' => 'KTP', 'issuing_country' => 'ID', 'id_number_encrypted' => '5171000000000001',
        ]);

        $this->merge($keep, $duplicate->id)->assertSessionHasNoErrors();

        $kept = $this->fresh($keep);
        $this->assertSame('Liam', $kept->first_name);
        $this->assertTrue((bool) $kept->is_blacklisted);
        $this->assertSame('Tagihan tidak dibayar', $kept->blacklist_reason);
        $this->assertStringContainsString('Bantal tambahan', $kept->preferences);
        $this->assertStringContainsString('Alergi kacang', $kept->preferences);
        // The kept identity document wins; it is not mixed with the duplicate's.
        $this->assertSame('PASSPORT', $kept->doc_type);
        $this->assertSame('AU', $kept->issuing_country);
        $this->assertSame('PA111111', $kept->id_number_encrypted);
    }

    public function test_merges_are_refused_unless_safe(): void
    {
        $keep = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor']);
        $duplicate = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor']);

        // Front desk cannot merge.
        $this->merge($keep, $duplicate->id, $this->staff('front_desk'))->assertForbidden();
        $this->assertNotNull($this->fresh($duplicate));

        // Not into itself.
        $this->merge($keep, $keep->id)->assertSessionHasErrors('duplicate_id');

        // Not across tenants, either way.
        $other = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'other-' . Str::random(4)]);
        $foreign = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor'], $other);
        $this->merge($keep, $foreign->id)->assertSessionHasErrors('duplicate_id');
        $this->assertNotNull($this->fresh($foreign));
        $this->merge($foreign, $duplicate->id)->assertNotFound();

        // Not with an erased profile on either side.
        $erased = $this->guest(['first_name' => 'Gone', 'last_name' => 'Guest']);
        $this->asTenant(fn () => app(GuestComplianceService::class)->anonymizeGuestPii($erased));
        $this->merge($keep, $erased->id)->assertSessionHasErrors('duplicate_id');
        $this->merge($erased, $duplicate->id)->assertSessionHasErrors('duplicate_id');

        $this->assertNotNull($this->fresh($duplicate));
        $this->assertNotNull($this->fresh($erased));
        $this->assertSame(0, AuditLog::withoutGlobalScopes()->where('action', 'guest.merged')->count());
    }

    public function test_the_profile_suggests_likely_duplicates_to_managers(): void
    {
        $keep = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'Liam@Example.com', 'phone' => '+61400111222']);
        $sameEmail = $this->guest(['first_name' => 'L', 'last_name' => 'C', 'email' => 'liam@example.com']);
        $samePhone = $this->guest(['first_name' => 'William', 'last_name' => 'C', 'phone' => '+61400111222']);
        $sameName = $this->guest(['first_name' => 'liam', 'last_name' => 'connor']);
        $this->guest(['first_name' => 'Liam', 'last_name' => 'Hartono', 'email' => 'other@example.com']);
        $erased = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'liam@example.com']);
        $this->asTenant(fn () => app(GuestComplianceService::class)->anonymizeGuestPii($erased));
        $other = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'other-' . Str::random(4)]);
        $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor', 'email' => 'liam@example.com'], $other);

        $this->actingAs($this->manager)->withSession(['active_property_id' => $this->property->id])
            ->get("/guests/{$keep->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can_merge', true)
                ->has('duplicates', 3)
                ->where('duplicates', fn ($rows) => collect($rows)->pluck('id')->sort()->values()->all()
                    === collect([$sameEmail->id, $samePhone->id, $sameName->id])->sort()->values()->all()));

        $this->actingAs($this->staff('front_desk'))->withSession(['active_property_id' => $this->property->id])
            ->get("/guests/{$keep->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can_merge', false)->has('duplicates', 0));
    }

    public function test_refusals_and_results_follow_the_language_the_staff_picked(): void
    {
        $keep = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor']);
        $duplicate = $this->guest(['first_name' => 'Liam', 'last_name' => 'Connor']);
        $merge = fn (string $locale, int $duplicateId) => $this->actingAs($this->manager)
            ->withSession(['active_property_id' => $this->property->id, 'locale' => $locale])
            ->post("/guests/{$keep->id}/merge", ['duplicate_id' => $duplicateId]);

        $merge('en', $keep->id)
            ->assertSessionHasErrors(['duplicate_id' => 'Pick another guest profile of this property group to merge.']);
        $merge('id', $keep->id)
            ->assertSessionHasErrors(['duplicate_id' => 'Pilih profil tamu lain dari properti grup ini untuk digabung.']);
        $merge('en', $duplicate->id)
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'The duplicate profile was merged into this one.');
    }
}

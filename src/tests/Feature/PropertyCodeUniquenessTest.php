<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\EnablesTwoFactor;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Regression: property codes are public identifiers (/book/{code}, payment and OTA
 * webhook URLs) and must be globally unique, otherwise a lookup by code can resolve
 * to another tenant's property.
 */
class PropertyCodeUniquenessTest extends TestCase
{
    use EnablesTwoFactor, GrantsRoles, RefreshDatabase;

    private const TOKEN = 'test-token';

    private function createTenant(string $label): Tenant
    {
        return Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => "Kala {$label} Group",
            'slug' => 'kala-' . strtolower($label) . '-' . Str::random(5),
        ]);
    }

    private function createProperty(Tenant $tenant, string $code): Property
    {
        return Property::create([
            'tenant_id' => $tenant->id,
            'name' => "Property {$code}",
            'code' => $code,
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function createOwner(Tenant $tenant): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $tenant->id,
            'name' => 'Kala Owner',
            'email' => 'owner.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
        ]);
        $user->save();

        return $this->grantRole($user);
    }

    private function postAs(User $user, string $uri, array $payload)
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    public function test_database_rejects_duplicate_property_code_across_tenants(): void
    {
        $this->createProperty($this->createTenant('Alpha'), 'KSN');

        $this->expectException(QueryException::class);

        $this->createProperty($this->createTenant('Beta'), 'KSN');
    }

    public function test_database_rejects_duplicate_property_code_differing_only_in_case(): void
    {
        $this->createProperty($this->createTenant('Alpha'), 'KSN');

        $this->expectException(QueryException::class);

        $this->createProperty($this->createTenant('Beta'), ' ksn ');
    }

    public function test_property_code_is_normalized_to_trimmed_uppercase_on_save(): void
    {
        $property = $this->createProperty($this->createTenant('Alpha'), '  ubd-01 ');

        $this->assertSame('UBD-01', Property::withoutGlobalScopes()->findOrFail($property->id)->code);
    }

    public function test_owner_cannot_create_branch_with_code_used_by_another_tenant(): void
    {
        $this->createProperty($this->createTenant('Victim'), 'CGU');

        $attackerTenant = $this->createTenant('Attacker');
        $this->createProperty($attackerTenant, 'ATK');
        $owner = $this->createOwner($attackerTenant);

        $this->postAs($owner, '/settings/properties', [
            'name' => 'Lookalike Canggu',
            'code' => 'cgu',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'night_audit_hour' => 2,
        ])->assertSessionHasErrors('code');

        $this->assertSame(1, Property::withoutGlobalScopes()->where('code', 'CGU')->count());
        $this->assertSame(1, Property::withoutGlobalScopes()->where('tenant_id', $attackerTenant->id)->count());
    }

    public function test_owner_can_still_create_branch_with_new_code(): void
    {
        $tenant = $this->createTenant('Main');
        $this->createProperty($tenant, 'MAIN');
        $owner = $this->createOwner($tenant);

        $this->postAs($owner, '/settings/properties', [
            'name' => 'Ubud Branch',
            'code' => 'ubd',
            'timezone' => 'Asia/Makassar',
            'currency_code' => 'IDR',
            'night_audit_hour' => 2,
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertTrue(
            Property::withoutGlobalScopes()->where('tenant_id', $tenant->id)->where('code', 'UBD')->exists()
        );
    }

    public function test_platform_admin_cannot_onboard_tenant_with_existing_property_code(): void
    {
        $this->createProperty($this->createTenant('Existing'), 'CBR');
        $admin = User::factory()->create(['tenant_id' => null, 'is_platform_admin' => true]);
        $this->enableTwoFactor($admin);

        $this->postAs($admin, '/admin/tenants', [
            'tenant_name' => 'Duplicate Code Group',
            'property_name' => 'Duplicate Resort',
            'property_code' => 'cbr',
            'owner_name' => 'Duplicate Owner',
            'owner_email' => 'owner.dup@kala.test',
            'owner_password' => 'SecurePass123',
        ])->assertSessionHasErrors('property_code');

        $this->assertFalse(Tenant::where('name', 'Duplicate Code Group')->exists());
        $this->assertFalse(User::where('email', 'owner.dup@kala.test')->exists());
    }

    public function test_find_by_public_code_is_case_insensitive_and_ignores_blank_codes(): void
    {
        $property = $this->createProperty($this->createTenant('Alpha'), 'KSN-7');

        $this->assertSame($property->id, Property::findByPublicCode(' ksn-7 ')?->id);
        $this->assertNull(Property::findByPublicCode('   '));
        $this->assertNull(Property::findByPublicCode('NOPE'));
    }
}

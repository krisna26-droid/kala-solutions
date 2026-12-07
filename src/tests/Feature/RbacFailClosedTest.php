<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\KalaPilotSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * Regression: a staff user without any role used to get full access
 * (EnsureStaffPermission only checked permissions when roles existed, and the
 * frontend received every permission). RBAC must be fail-closed.
 */
class RbacFailClosedTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'test-token';

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala RBAC Group',
            'slug' => 'kala-rbac-' . Str::random(5),
        ]);

        Property::create([
            'tenant_id' => $this->tenant->id,
            'name' => 'Kala Sidemen',
            'code' => 'KSD-' . Str::upper(Str::random(4)),
            'current_business_date' => '2026-12-10',
        ]);
    }

    private function staff(string $label = 'staff', bool $platformAdmin = false): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => $platformAdmin ? null : $this->tenant->id,
            'name' => ucfirst($label),
            'email' => $label . '.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('password'),
            'email_verified_at' => now(),
            'is_platform_admin' => $platformAdmin,
        ])->save();

        return $user;
    }

    private function hasRole(User $user, string $role): bool
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->setPermissionsTeamId($user->tenant_id);
        $has = $user->fresh()->hasRole($role);
        $registrar->setPermissionsTeamId(null);

        return $has;
    }

    // ------------------------------------------------------------------ fail-closed access

    public function test_staff_without_a_role_is_denied_every_staff_module(): void
    {
        $this->withoutVite();
        $roleless = $this->staff();

        foreach (['/dashboard', '/reservations', '/folios/1', '/guests', '/housekeeping', '/rates', '/settings'] as $uri) {
            $this->actingAs($roleless)->get($uri)->assertForbidden();
        }
    }

    public function test_role_based_access_still_works(): void
    {
        $this->withoutVite();
        $housekeeping = $this->grantRole($this->staff('hk'), 'housekeeping');

        $this->actingAs($housekeeping)->get('/housekeeping')->assertOk();
        $this->actingAs($housekeeping)->get('/settings')->assertForbidden();
    }

    public function test_login_lands_on_the_dashboard_that_every_role_can_open(): void
    {
        $housekeeping = $this->grantRole($this->staff('hk'), 'housekeeping');

        $this->withSession(['_token' => self::TOKEN])->post('/login', [
            '_token' => self::TOKEN,
            'email' => $housekeeping->email,
            'password' => 'password',
        ], ['X-CSRF-TOKEN' => self::TOKEN])->assertRedirect(route('dashboard.index'));
    }

    // ------------------------------------------------------------------ migration helper

    public function test_assign_missing_roles_dry_run_lists_users_without_writing(): void
    {
        $roleless = $this->staff();

        $this->artisan('kala:assign-missing-roles', ['--dry-run' => true])
            ->expectsOutputToContain($roleless->email)
            ->assertExitCode(0);

        $this->assertFalse($this->hasRole($roleless, 'owner'));
    }

    public function test_assign_missing_roles_preserves_current_access_and_skips_others(): void
    {
        $this->withoutVite();
        $roleless = $this->staff();
        $frontDesk = $this->grantRole($this->staff('fd'), 'front_desk');
        $admin = $this->staff('admin', platformAdmin: true);

        $this->artisan('kala:assign-missing-roles')->assertExitCode(0);

        $this->assertTrue($this->hasRole($roleless, 'owner'));
        $this->assertFalse($this->hasRole($frontDesk, 'owner'), 'Users that already have a role must not be changed.');
        $this->assertSame(0, $admin->fresh()->roles()->count(), 'Platform admins are not tenant staff.');

        $this->actingAs($roleless->fresh())->get('/settings')->assertOk();
    }

    public function test_pilot_seeder_gives_the_owner_an_explicit_owner_role(): void
    {
        $this->seed(KalaPilotSeeder::class);

        $owners = User::query()->whereNotNull('tenant_id')->where('is_platform_admin', false)->get();
        $this->assertNotEmpty($owners);

        foreach ($owners as $owner) {
            $this->assertTrue($this->hasRole($owner, 'owner'), "Seeded user {$owner->email} must have the owner role.");
        }
    }
}

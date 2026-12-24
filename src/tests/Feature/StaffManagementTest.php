<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\GrantsRoles;
use Tests\TestCase;

/**
 * C10.1: the owner keeps the staff list current. Someone who leaves is deactivated (they cannot
 * sign in and an open session ends at the next click), can be reactivated, and a forgotten
 * password is replaced by the owner. Names and emails can be corrected. The property can never
 * be left without an active owner. Every change is on the audit log, without the passwords.
 */
class StaffManagementTest extends TestCase
{
    use GrantsRoles, RefreshDatabase;

    private const TOKEN = 'staff-management-token';

    private Tenant $tenant;

    private Property $property;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Kala Staff Co', 'slug' => 'kala-staff-' . Str::random(4), 'status' => 'active']);
        $this->property = Property::create(['tenant_id' => $this->tenant->id, 'name' => 'Kala Staff', 'code' => 'ST' . Str::upper(Str::random(3)), 'current_business_date' => '2026-12-10']);
        $this->owner = $this->staff('owner', 'owner@kala.test');
    }

    private function staff(string $role, ?string $email = null, ?Tenant $tenant = null): User
    {
        $user = new User;
        $user->forceFill([
            'tenant_id' => ($tenant ?? $this->tenant)->id,
            'name' => ucfirst(str_replace('_', ' ', $role)) . ' ' . Str::random(3),
            'email' => $email ?? $role . '.' . Str::random(6) . '@kala.test',
            'password' => Hash::make('old-password'),
        ])->save();

        return $this->grantRole($user, $role);
    }

    /** Roles are kept per tenant; outside a request no tenant is set, so check with the user's own. */
    private function hasRoleInTenant(User $user, string $role): bool
    {
        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        $registrar->setPermissionsTeamId($user->tenant_id);
        $has = $user->fresh()->hasRole($role);
        $registrar->setPermissionsTeamId($previous);

        return $has;
    }

    private function as(User $user, string $uri, array $payload = [])
    {
        return $this->actingAs($user)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id])
            ->post($uri, ['_token' => self::TOKEN] + $payload, ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    private function login(string $email, string $password)
    {
        // Start as a visitor: earlier requests in the test were made as the owner.
        $this->app['auth']->forgetGuards();

        return $this->withSession(['_token' => self::TOKEN])
            ->post('/login', ['_token' => self::TOKEN, 'email' => $email, 'password' => $password], ['X-CSRF-TOKEN' => self::TOKEN]);
    }

    public function test_a_deactivated_staff_member_cannot_sign_in_and_is_signed_out(): void
    {
        $desk = $this->staff('front_desk', 'desk@kala.test');
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $desk->id, 'payload' => '', 'last_activity' => time()]);

        $this->as($this->owner, "/settings/staff/{$desk->id}/deactivate")
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertNotNull($desk->fresh()->deactivated_at);
        $this->assertSame(0, DB::table('sessions')->where('user_id', $desk->id)->count());

        // A session that was already open ends at the next request.
        $this->actingAs($desk->fresh())->withSession(['active_property_id' => $this->property->id])
            ->get('/dashboard')->assertRedirect('/login');
        $this->assertGuest();

        // Signing in again is refused, even with the right password.
        $this->login('desk@kala.test', 'old-password')->assertSessionHasErrors('email');
        $this->assertGuest();

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'staff.deactivated')->sole();
        $this->assertSame($this->owner->id, (int) $audit->actor_id);
        $this->assertSame($desk->id, (int) $audit->auditable_id);
    }

    public function test_a_deactivated_staff_member_can_be_reactivated(): void
    {
        $desk = $this->staff('front_desk', 'desk@kala.test');
        $this->as($this->owner, "/settings/staff/{$desk->id}/deactivate")->assertSessionHasNoErrors();

        $this->as($this->owner, "/settings/staff/{$desk->id}/reactivate")->assertSessionHasNoErrors()->assertSessionHas('success');

        $this->assertNull($desk->fresh()->deactivated_at);
        $this->login('desk@kala.test', 'old-password')->assertRedirect(route('dashboard.index'));
        $this->assertAuthenticatedAs($desk->fresh());
        $this->assertSame(1, AuditLog::withoutGlobalScopes()->where('action', 'staff.reactivated')->count());
    }

    public function test_the_owner_sets_a_new_password_and_old_sessions_end(): void
    {
        $desk = $this->staff('front_desk', 'desk@kala.test');
        DB::table('sessions')->insert(['id' => Str::random(40), 'user_id' => $desk->id, 'payload' => '', 'last_activity' => time()]);

        $this->as($this->owner, "/settings/staff/{$desk->id}/password", ['password' => 'short'])->assertSessionHasErrors('password');

        $this->as($this->owner, "/settings/staff/{$desk->id}/password", ['password' => 'new-password-2027'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertTrue(Hash::check('new-password-2027', $desk->fresh()->password));
        $this->assertSame(0, DB::table('sessions')->where('user_id', $desk->id)->count());
        $this->login('desk@kala.test', 'old-password')->assertSessionHasErrors('email');
        $this->login('desk@kala.test', 'new-password-2027')->assertRedirect(route('dashboard.index'));
        $this->assertAuthenticatedAs($desk->fresh());

        $audit = AuditLog::withoutGlobalScopes()->where('action', 'staff.password_reset')->sole();
        $this->assertStringNotContainsString('new-password-2027', json_encode($audit->metadata));
    }

    public function test_name_and_email_can_be_corrected(): void
    {
        $desk = $this->staff('front_desk', 'desk@kala.test');
        $this->staff('housekeeping', 'taken@kala.test');

        $this->as($this->owner, "/settings/staff/{$desk->id}", ['name' => 'Made Desk', 'email' => 'TAKEN@kala.test'])
            ->assertSessionHasErrors('email');
        $this->as($this->owner, "/settings/staff/{$desk->id}", ['name' => 'Made Desk', 'email' => ' Made.Desk@Kala.test '])
            ->assertSessionHasNoErrors();

        $fresh = $desk->fresh();
        $this->assertSame('Made Desk', $fresh->name);
        $this->assertSame('made.desk@kala.test', $fresh->email);
        $this->assertSame(['name', 'email'], AuditLog::withoutGlobalScopes()->where('action', 'staff.updated')->sole()->metadata['fields']);
    }

    public function test_the_property_always_keeps_an_active_owner(): void
    {
        // The only owner cannot switch themself off or give up the owner role.
        $this->as($this->owner, "/settings/staff/{$this->owner->id}/deactivate")->assertSessionHasErrors('staff');
        $this->as($this->owner, "/settings/staff/{$this->owner->id}/role", ['role' => 'manager'])->assertSessionHasErrors('staff');
        $this->assertNull($this->owner->fresh()->deactivated_at);
        $this->assertTrue($this->hasRoleInTenant($this->owner, 'owner'));

        // With a second active owner, the first can be switched off by the second.
        $second = $this->staff('owner');
        $this->as($second, "/settings/staff/{$this->owner->id}/deactivate")->assertSessionHasNoErrors();
        $this->assertNotNull($this->owner->fresh()->deactivated_at);

        // Nobody deactivates their own account.
        $this->as($second, "/settings/staff/{$second->id}/deactivate")->assertSessionHasErrors('staff');
    }

    public function test_only_owners_manage_staff_and_only_their_own(): void
    {
        $desk = $this->staff('front_desk');
        $manager = $this->staff('manager');
        $foreignTenant = Tenant::create(['uuid' => (string) Str::uuid(), 'name' => 'Other', 'slug' => 'other-' . Str::random(4), 'status' => 'active']);
        $foreign = $this->staff('front_desk', null, $foreignTenant);

        $this->as($manager, "/settings/staff/{$desk->id}/deactivate")->assertForbidden();
        $this->as($desk, "/settings/staff/{$desk->id}/password", ['password' => 'new-password-2027'])->assertForbidden();
        $this->as($this->owner, "/settings/staff/{$foreign->id}/deactivate")->assertNotFound();
        $this->as($this->owner, "/settings/staff/{$foreign->id}/password", ['password' => 'new-password-2027'])->assertNotFound();

        $this->assertNull($desk->fresh()->deactivated_at);
        $this->assertNull($foreign->fresh()->deactivated_at);
    }

    public function test_settings_lists_staff_with_their_status(): void
    {
        $desk = $this->staff('front_desk');
        $this->as($this->owner, "/settings/staff/{$desk->id}/deactivate");

        $this->actingAs($this->owner)->withSession(['active_property_id' => $this->property->id])
            ->get('/settings')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('staff.0.id', $this->owner->id)
                ->where('staff.0.active', true)
                ->where('staff.0.is_me', true)
                ->where('staff.1.id', $desk->id)
                ->where('staff.1.active', false));
    }

    public function test_messages_follow_the_chosen_language(): void
    {
        $this->actingAs($this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => 'id'])
            ->post("/settings/staff/{$this->owner->id}/deactivate", ['_token' => self::TOKEN], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertSessionHasErrors(['staff' => 'Anda tidak bisa menonaktifkan akun sendiri.']);

        $desk = $this->staff('front_desk');
        $this->actingAs($this->owner)
            ->withSession(['_token' => self::TOKEN, 'active_property_id' => $this->property->id, 'locale' => 'id'])
            ->post("/settings/staff/{$desk->id}/deactivate", ['_token' => self::TOKEN], ['X-CSRF-TOKEN' => self::TOKEN])
            ->assertSessionHas('success', "{$desk->name} tidak bisa login lagi.");
    }
}

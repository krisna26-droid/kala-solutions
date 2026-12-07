<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Concerns\EnablesTwoFactor;
use Tests\TestCase;

/**
 * Break-glass recovery when a user loses both the authenticator and the recovery codes.
 */
class ResetTwoFactorCommandTest extends TestCase
{
    use EnablesTwoFactor, RefreshDatabase;

    private const REASON = 'Lost phone, identity verified on call (ticket SUP-1042)';

    private function makeUser(bool $platformAdmin = false): User
    {
        $tenant = $platformAdmin ? null : Tenant::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Kala Reset Group',
            'slug' => 'kala-reset-' . Str::random(5),
        ]);

        $user = new User;
        $user->forceFill([
            'tenant_id' => $tenant?->id,
            'name' => $platformAdmin ? 'Platform Admin' : 'Owner',
            'email' => Str::lower(Str::random(8)) . '@kala.test',
            'password' => Hash::make('Password123!'),
            'is_platform_admin' => $platformAdmin,
            'remember_token' => Str::random(60),
        ])->save();
        $this->enableTwoFactor($user);

        return $user->fresh();
    }

    private function addSession(User $user): string
    {
        $id = Str::random(40);
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $user->id,
            'ip_address' => '203.0.113.9',
            'user_agent' => 'phpunit',
            'payload' => base64_encode('a:0:{}'),
            'last_activity' => now()->getTimestamp(),
        ]);

        return $id;
    }

    public function test_reset_disables_two_factor_revokes_sessions_and_is_audited(): void
    {
        config(['session.driver' => 'database']);
        $user = $this->makeUser();
        $bystander = $this->makeUser();
        $this->addSession($user);
        $this->addSession($user);
        $keptSession = $this->addSession($bystander);
        $rememberToken = $user->remember_token;

        $this->artisan('kala:reset-two-factor', [
            'email' => strtoupper($user->email),
            '--reason' => self::REASON,
            '--force' => true,
        ])->assertSuccessful();

        $user->refresh();
        $this->assertFalse($user->hasTwoFactorEnabled());
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertNotSame($rememberToken, $user->remember_token);

        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertTrue(DB::table('sessions')->where('id', $keptSession)->exists());
        $this->assertTrue($bystander->fresh()->hasTwoFactorEnabled());

        $platformAudit = DB::table('platform_audit_logs')
            ->where('action', 'security.two_factor.reset')
            ->where('subject_user_id', $user->id)
            ->first();
        $this->assertNotNull($platformAudit);
        $this->assertSame(self::REASON, json_decode((string) $platformAudit->metadata, true)['reason']);
        $this->assertSame(2, json_decode((string) $platformAudit->metadata, true)['sessions_revoked']);

        $this->assertTrue(
            AuditLog::withoutGlobalScopes()
                ->where('tenant_id', $user->tenant_id)
                ->where('action', 'security.two_factor.reset')
                ->where('auditable_id', $user->id)
                ->exists()
        );
    }

    public function test_reset_platform_admin_is_audited_and_forces_re_enrollment(): void
    {
        $admin = $this->makeUser(platformAdmin: true);

        $this->artisan('kala:reset-two-factor', [
            'email' => $admin->email,
            '--reason' => self::REASON,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertFalse($admin->fresh()->hasTwoFactorEnabled());
        $this->assertTrue(
            DB::table('platform_audit_logs')
                ->where('action', 'security.two_factor.reset')
                ->where('subject_user_id', $admin->id)
                ->exists()
        );

        $this->actingAs($admin->fresh())->get('/admin')->assertRedirect(route('account.security'));
    }

    public function test_reason_is_required(): void
    {
        $user = $this->makeUser();

        $this->artisan('kala:reset-two-factor', ['email' => $user->email, '--force' => true])->assertFailed();
        $this->artisan('kala:reset-two-factor', ['email' => $user->email, '--reason' => '  ', '--force' => true])->assertFailed();

        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
        $this->assertSame(0, DB::table('platform_audit_logs')->count());
    }

    public function test_declining_the_confirmation_changes_nothing(): void
    {
        $user = $this->makeUser();

        $this->artisan('kala:reset-two-factor', ['email' => $user->email, '--reason' => self::REASON])
            ->expectsConfirmation("Reset 2FA for {$user->email}? They will have to sign in again and re-enroll.", 'no')
            ->assertFailed();

        $this->assertTrue($user->fresh()->hasTwoFactorEnabled());
        $this->assertSame(0, DB::table('platform_audit_logs')->count());
    }

    public function test_unknown_email_fails(): void
    {
        $this->artisan('kala:reset-two-factor', [
            'email' => 'nobody@kala.test',
            '--reason' => self::REASON,
            '--force' => true,
        ])->assertFailed();
    }

    public function test_user_without_two_factor_is_left_untouched(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();

        $this->artisan('kala:reset-two-factor', [
            'email' => $user->email,
            '--reason' => self::REASON,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertSame(0, DB::table('platform_audit_logs')->count());
    }
}

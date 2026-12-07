<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\PlatformAuditLog;
use App\Models\User;
use App\Services\Auth\TwoFactorAuthenticationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Break-glass recovery for a user who lost both the authenticator and the recovery codes.
 *
 * Verify the person's identity out-of-band before running this. The reset disables 2FA,
 * rotates the remember-me token, revokes every database session of the user and is written
 * to the platform audit trail (and to the tenant's audit log for tenant staff).
 * Platform admins are forced to re-enroll at their next sign-in.
 */
class ResetTwoFactorCommand extends Command
{
    protected $signature = 'kala:reset-two-factor
        {email : Email address of the user}
        {--reason= : Required. Why the reset is needed and how identity was verified (e.g. ticket number)}
        {--force : Skip the confirmation prompt}';

    protected $description = 'Disable 2FA for a user who lost their authenticator and recovery codes (audited)';

    public function handle(TwoFactorAuthenticationService $twoFactor): int
    {
        $reason = trim((string) $this->option('reason'));

        if (mb_strlen($reason) < 5) {
            $this->error('A --reason is required (at least 5 characters): why, and how identity was verified.');

            return self::FAILURE;
        }

        $email = trim((string) $this->argument('email'));
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $this->error("No user found with email [{$email}].");

            return self::FAILURE;
        }

        if (! $user->hasTwoFactorEnabled()) {
            $this->info("2FA is not enabled for [{$user->email}]; nothing to reset.");

            return self::SUCCESS;
        }

        $this->table(['user_id', 'name', 'email', 'tenant_id', 'platform_admin', '2fa_since'], [[
            $user->id,
            $user->name,
            $user->email,
            $user->tenant_id ?? '-',
            $user->is_platform_admin ? 'yes' : 'no',
            $user->two_factor_confirmed_at?->toDateTimeString() ?? '-',
        ]]);

        if (! $this->option('force')
            && ! $this->confirm("Reset 2FA for {$user->email}? They will have to sign in again and re-enroll.")) {
            $this->warn('Aborted; nothing changed.');

            return self::FAILURE;
        }

        $sessionsRevoked = DB::transaction(function () use ($user, $twoFactor, $reason): ?int {
            $twoFactor->disable($user);
            $revoked = $this->revokeSessions($user);

            $metadata = [
                'reason' => $reason,
                'via' => 'console',
                'email' => $user->email,
                'sessions_revoked' => $revoked,
            ];

            PlatformAuditLog::create([
                'actor_id' => null,
                'subject_user_id' => $user->id,
                'action' => 'security.two_factor.reset',
                'metadata' => $metadata,
            ]);

            if ($user->tenant_id !== null) {
                AuditLog::withoutGlobalScopes()->create([
                    'tenant_id' => $user->tenant_id,
                    'actor_id' => null,
                    'action' => 'security.two_factor.reset',
                    'auditable_type' => User::class,
                    'auditable_id' => $user->id,
                    'metadata' => $metadata,
                ]);
            }

            return $revoked;
        });

        Log::warning('2FA reset via console.', [
            'user_id' => $user->id,
            'reason' => $reason,
            'sessions_revoked' => $sessionsRevoked,
        ]);

        $this->info("2FA reset for [{$user->email}].");
        $this->line($sessionsRevoked === null
            ? '<comment>Sessions were not revoked: the session driver is not "database". If the account may be compromised, flush that session store (do NOT rotate APP_KEY: it encrypts 2FA secrets and gateway credentials).</comment>'
            : "Revoked {$sessionsRevoked} active session(s).");

        if ($user->is_platform_admin) {
            $this->line('Platform admin: 2FA enrollment will be required at the next sign-in.');
        }

        return self::SUCCESS;
    }

    /** Deletes the user's sessions when they live in the database; null when that is not possible. */
    private function revokeSessions(User $user): ?int
    {
        if (config('session.driver') !== 'database') {
            return null;
        }

        return DB::connection(config('session.connection'))
            ->table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->delete();
    }
}

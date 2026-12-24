<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Changes to staff accounts made by an owner. A tenant always keeps at least one active owner,
 * nobody switches off their own account, and every change is written to the audit log
 * (never the password itself).
 */
class StaffAccountService
{
    public function deactivate(User $actor, User $staff): void
    {
        if ($actor->is($staff)) {
            $this->refuse('errors.staff_cannot_deactivate_self');
        }

        if (! $staff->isActive()) {
            return;
        }

        if ($this->isOwner($staff)) {
            $this->ensureAnotherActiveOwner($staff);
        }

        DB::transaction(function () use ($actor, $staff): void {
            $staff->forceFill([
                'deactivated_at' => now(),
                'remember_token' => Str::random(60),
            ])->save();
            $this->endSessions($staff);
            $this->audit($actor, $staff, 'staff.deactivated');
        });
    }

    public function reactivate(User $actor, User $staff): void
    {
        if ($staff->isActive()) {
            return;
        }

        DB::transaction(function () use ($actor, $staff): void {
            $staff->forceFill(['deactivated_at' => null])->save();
            $this->audit($actor, $staff, 'staff.reactivated');
        });
    }

    public function resetPassword(User $actor, User $staff, string $password): void
    {
        DB::transaction(function () use ($actor, $staff, $password): void {
            $staff->forceFill([
                'password' => Hash::make($password),
                'remember_token' => Str::random(60),
            ])->save();
            $this->endSessions($staff);
            $this->audit($actor, $staff, 'staff.password_reset');
        });
    }

    /**
     * @param  array{name: string, email: string}  $data
     */
    public function update(User $actor, User $staff, array $data): void
    {
        $staff->fill(['name' => $data['name'], 'email' => $data['email']]);
        $fields = array_values(array_intersect(['name', 'email'], array_keys($staff->getDirty())));

        if ($fields === []) {
            return;
        }

        DB::transaction(function () use ($actor, $staff, $fields): void {
            $staff->save();
            $this->audit($actor, $staff, 'staff.updated', ['fields' => $fields]);
        });
    }

    /** Refuses to take the owner role away from the tenant's last active owner. */
    public function ensureRoleChangeKeepsAnOwner(User $staff, string $newRole): void
    {
        if ($newRole !== 'owner' && $staff->isActive() && $this->isOwner($staff)) {
            $this->ensureAnotherActiveOwner($staff);
        }
    }

    private function isOwner(User $user): bool
    {
        return $user->hasRole('owner');
    }

    private function ensureAnotherActiveOwner(User $staff): void
    {
        $others = User::query()
            ->where('tenant_id', $staff->tenant_id)
            ->whereKeyNot($staff->getKey())
            ->whereNull('deactivated_at')
            ->role('owner')
            ->exists();

        if (! $others) {
            $this->refuse('errors.staff_last_owner');
        }
    }

    private function endSessions(User $staff): void
    {
        DB::table((string) config('session.table', 'sessions'))->where('user_id', $staff->id)->delete();
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function audit(User $actor, User $staff, string $action, array $metadata = []): void
    {
        AuditLog::create([
            'tenant_id' => $staff->tenant_id,
            'actor_id' => $actor->id,
            'action' => $action,
            'auditable_type' => User::class,
            'auditable_id' => $staff->id,
            'metadata' => ['email' => $staff->email] + $metadata,
        ]);
    }

    private function refuse(string $key): never
    {
        throw ValidationException::withMessages(['staff' => __($key)]);
    }
}

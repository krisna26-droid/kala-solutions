<?php

declare(strict_types=1);

namespace App\Services\Security;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;

/** C10.3: signing in and out goes on the tenant's activity log (platform admins have no tenant). */
final class SignInAudit
{
    /** @param  array<string, mixed>  $details */
    public static function record(User $user, string $action, Request $request, array $details = []): void
    {
        if ($user->tenant_id === null) {
            return;
        }

        AuditLog::create([
            'tenant_id' => $user->tenant_id,
            'actor_id' => $user->id,
            'action' => $action,
            'auditable_type' => User::class,
            'auditable_id' => $user->id,
            'metadata' => ['ip' => $request->ip()] + $details,
        ]);
    }
}

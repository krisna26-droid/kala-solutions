<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureStaffPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        if ($user === null) {
            abort(401);
        }

        // Super Admin saat impersonate memiliki akses penuh
        if ((bool) $user->is_platform_admin) {
            return $next($request);
        }

        // Fail-closed: staff must hold a role that grants the permission.
        // A user without any role has no permissions and is denied.
        // "a|b" means any one of the listed permissions is enough.
        $permissions = array_filter(explode('|', $permission));
        if (! collect($permissions)->contains(fn (string $p): bool => $user->can($p))) {
            abort(403, "You do not have permission ({$permission}) to access this module.");
        }

        return $next($request);
    }
}

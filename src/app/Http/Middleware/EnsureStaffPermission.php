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

        // Jika user memiliki role Spatie, wajib punya permission terkait
        if ($user->roles()->exists() && ! $user->can($permission)) {
            abort(403, "You do not have permission ({$permission}) to access this module.");
        }

        return $next($request);
    }
}

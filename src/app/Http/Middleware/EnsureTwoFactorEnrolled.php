<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Users for whom 2FA is mandatory (platform admins) can only reach their security settings,
 * logout and the language switch until they have enrolled.
 */
final class EnsureTwoFactorEnrolled
{
    private const ALLOWED_ROUTES = ['logout', 'locale.update'];

    private const ALLOWED_PREFIXES = ['account.'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->requiresTwoFactor() || $user->hasTwoFactorEnabled()) {
            return $next($request);
        }

        $routeName = (string) ($request->route()?->getName() ?? '');

        if (in_array($routeName, self::ALLOWED_ROUTES, true)) {
            return $next($request);
        }

        foreach (self::ALLOWED_PREFIXES as $prefix) {
            if (str_starts_with($routeName, $prefix)) {
                return $next($request);
            }
        }

        $message = 'Akun platform admin wajib mengaktifkan autentikasi dua faktor (2FA) sebelum melanjutkan.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return redirect()->route('account.security')->with('error', $message);
    }
}

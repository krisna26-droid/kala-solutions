<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * ADR-0003: platform-admin impersonation is read-only.
 *
 * While an admin is impersonating a tenant, every state-changing request is refused,
 * except leaving the impersonation, logging out and UI preferences. Guest PII exports
 * are refused even though they are GET requests.
 */
final class EnforceReadOnlyImpersonation
{
    /** Route names that stay writable while impersonating. */
    private const ALLOWED_WRITE_ROUTES = [
        'logout',
        'locale.update',
        'properties.switch',
    ];

    /** Route-name prefixes that stay writable (the admin portal and the admin's own account security). */
    private const ALLOWED_WRITE_PREFIXES = ['admin.', 'account.'];

    /** Read routes that export guest PII. */
    private const BLOCKED_READ_ROUTES = [
        'guests.documents.download',
        'compliance.apoa.download',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->isImpersonating($request)) {
            return $next($request);
        }

        $routeName = (string) ($request->route()?->getName() ?? '');

        if (in_array($routeName, self::BLOCKED_READ_ROUTES, true)) {
            $this->logBlocked($request, $routeName);
            abort(403, 'Guest personal data cannot be exported while impersonating a tenant.');
        }

        if ($request->isMethodSafe() || $this->isAllowedWrite($routeName)) {
            return $next($request);
        }

        $this->logBlocked($request, $routeName);
        $message = 'Mode impersonation bersifat read-only: perubahan data tenant tidak diizinkan.';

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], 403);
        }

        return back()->with('error', $message);
    }

    private function isImpersonating(Request $request): bool
    {
        $user = $request->user();

        return $user !== null
            && (bool) $user->is_platform_admin
            && $request->hasSession()
            && $request->session()->has('impersonating_tenant_id');
    }

    private function isAllowedWrite(string $routeName): bool
    {
        if (in_array($routeName, self::ALLOWED_WRITE_ROUTES, true)) {
            return true;
        }

        foreach (self::ALLOWED_WRITE_PREFIXES as $prefix) {
            if (str_starts_with($routeName, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function logBlocked(Request $request, string $routeName): void
    {
        Log::warning('Blocked request during read-only impersonation.', [
            'admin_id' => $request->user()?->id,
            'tenant_id' => $request->session()->get('impersonating_tenant_id'),
            'method' => $request->method(),
            'route' => $routeName,
        ]);
    }
}

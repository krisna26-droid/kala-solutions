<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpFoundation\Response;

final class SetTenantContext
{
    public function __construct(private readonly TenantContext $tenantContext) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $registrar = app(PermissionRegistrar::class);

        if ($user !== null) {
            $impersonatedTenantId = (bool) $user->is_platform_admin
                ? $request->session()->get('impersonating_tenant_id')
                : null;

            $targetTenantId = $impersonatedTenantId ?? $user->tenant_id;

            if ($targetTenantId !== null) {
                $tenant = Tenant::query()->find($targetTenantId);

                if ($tenant !== null) {
                    if ($tenant->status !== 'active' && ! (bool) $user->is_platform_admin) {
                        abort(403, 'This property account is currently suspended. Please contact Kala Solutions support.');
                    }

                    $this->tenantContext->set($tenant);
                    $registrar->setPermissionsTeamId($tenant->id);
                }
            }
        }

        try {
            return $next($request);
        } finally {
            $this->tenantContext->clear();
            $registrar->setPermissionsTeamId(null);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Http\Controllers\PropertyLogoController;
use App\Models\Property;
use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function share(Request $request): array
    {
        $user = $request->user();
        $activeProperty = null;
        $properties = [];
        $impersonatingTenant = null;

        /** @var TenantContext $ctx */
        $ctx = app(TenantContext::class);
        if ($user !== null && $ctx->hasTenant()) {
            $activeProperty = Property::active();
            $properties = Property::query()
                ->orderBy('id')
                ->get(['id', 'name', 'code', 'currency_code', 'timezone', 'current_business_date'])
                ->map(fn (Property $p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'code' => $p->code,
                    'currency_code' => $p->currency_code,
                    'timezone' => $p->timezone,
                    'current_business_date' => $p->current_business_date?->toDateString(),
                ])
                ->values()
                ->all();
        }

        if ($user !== null && (bool) $user->is_platform_admin) {
            $impId = $request->session()->get('impersonating_tenant_id');
            if ($impId) {
                $impersonatingTenant = Tenant::query()->find($impId);
            }
        }

        return [
            ...parent::share($request),
            'locale' => app()->getLocale(),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_platform_admin' => (bool) $user->is_platform_admin,
                    'roles' => $user->getRoleNames()->values()->all(),
                    // Mirrors EnsureStaffPermission: platform admins see everything,
                    // staff only what their role grants (no role = no permissions).
                    'permissions' => $user->is_platform_admin
                        ? ['view_dashboard', 'manage_operations', 'manage_guests', 'manage_housekeeping', 'manage_finance', 'manage_rates', 'manage_settings']
                        : $user->getAllPermissions()->pluck('name')->values()->all(),
                ] : null,
            ],
            'impersonation' => $impersonatingTenant ? [
                'active' => true,
                'tenant_id' => $impersonatingTenant->id,
                'tenant_name' => $impersonatingTenant->name,
            ] : ['active' => false],
            'activeProperty' => $activeProperty ? [
                'id' => $activeProperty->id,
                'name' => $activeProperty->name,
                'code' => $activeProperty->code,
                'currency_code' => $activeProperty->currency_code,
                'timezone' => $activeProperty->timezone,
                'current_business_date' => $activeProperty->current_business_date?->toDateString(),
                // The hotel's own logo for the sidebar; null shows the product name instead.
                'logo_url' => PropertyLogoController::url($activeProperty),
            ] : null,
            'properties' => $properties,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}

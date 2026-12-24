<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Security\RbacSetupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\PermissionRegistrar;

class PlatformAdminController extends Controller
{
    public function index(): Response
    {
        $tenants = Tenant::query()
            // Property is tenant-scoped and fails closed outside a tenant context, so count it
            // without the scope; the tenant id in the relation already confines the count.
            ->withCount(['properties' => fn ($query) => $query->withoutGlobalScopes()])
            ->orderByDesc('id')
            ->get()
            ->map(function (Tenant $t): array {
                $usersCount = User::query()->where('tenant_id', $t->id)->count();
                $resCount = Reservation::withoutGlobalScopes()->where('tenant_id', $t->id)->count();
                $firstProp = Property::withoutGlobalScopes()->where('tenant_id', $t->id)->first();

                return [
                    'id' => $t->id,
                    'uuid' => $t->uuid,
                    'name' => $t->name,
                    'slug' => $t->slug,
                    'status' => $t->status ?? 'active',
                    'properties_count' => $t->properties_count,
                    'users_count' => $usersCount,
                    'reservations_count' => $resCount,
                    'primary_property' => $firstProp ? "{$firstProp->name} ({$firstProp->code})" : '-',
                    'created_at' => $t->created_at?->toDateString(),
                ];
            })->values();

        $kpis = [
            'total_tenants' => $tenants->count(),
            'active_tenants' => $tenants->where('status', 'active')->count(),
            'suspended_tenants' => $tenants->where('status', 'suspended')->count(),
            'total_properties' => Property::withoutGlobalScopes()->count(),
            'total_reservations' => Reservation::withoutGlobalScopes()->count(),
        ];

        return Inertia::render('Admin/Index', [
            'kpis' => $kpis,
            'tenants' => $tenants,
        ]);
    }

    public function storeTenant(Request $request): RedirectResponse
    {
        $request->merge(['property_code' => Property::normalizeCode((string) $request->input('property_code', ''))]);

        $data = $request->validate([
            'tenant_name' => ['required', 'string', 'max:120'],
            'property_name' => ['required', 'string', 'max:120'],
            // Globally unique: the code is the public booking/webhook identifier.
            'property_code' => ['required', 'string', 'max:16', 'alpha_dash', Rule::unique('properties', 'code')],
            'owner_name' => ['required', 'string', 'max:100'],
            'owner_email' => ['required', 'email', 'max:150', 'unique:users,email'],
            'owner_password' => ['required', 'string', 'min:8'],
        ], [
            'property_code.unique' => __('errors.property_code_taken'),
        ]);

        DB::transaction(function () use ($data): void {
            $slug = Str::slug($data['tenant_name']).'-'.Str::lower(Str::random(4));

            $tenant = Tenant::create([
                'name' => trim($data['tenant_name']),
                'slug' => $slug,
                'status' => 'active',
                'solo_owner_mode' => false,
            ]);

            $property = new Property;
            $property->forceFill([
                'tenant_id' => $tenant->id,
                'uuid' => (string) Str::uuid(),
                'name' => trim($data['property_name']),
                'code' => strtoupper(trim($data['property_code'])),
                'timezone' => 'Asia/Makassar',
                'currency_code' => 'IDR',
                'current_business_date' => now('Asia/Makassar')->toDateString(),
                'night_audit_hour' => 2,
            ]);
            $property->save();

            $owner = new User;
            $owner->forceFill([
                'tenant_id' => $tenant->id,
                'name' => trim($data['owner_name']),
                'email' => strtolower(trim($data['owner_email'])),
                'password' => Hash::make($data['owner_password']),
                'is_platform_admin' => false,
                'email_verified_at' => now(),
            ]);
            $owner->save();
            RbacSetupService::sync();
            $registrar = app(PermissionRegistrar::class);
            $registrar->setPermissionsTeamId($tenant->id);
            $owner->assignRole('owner');
            $registrar->setPermissionsTeamId(null);
        });

        return back()->with('success', __('flash.tenant_created', ['name' => $data['tenant_name']]));
    }

    public function toggleStatus(int $tenant): RedirectResponse
    {
        $model = Tenant::query()->findOrFail($tenant);
        $newStatus = $model->status === 'active' ? 'suspended' : 'active';
        $model->update(['status' => $newStatus]);

        return back()->with('success', __('flash.tenant_status', ['name' => $model->name, 'status' => $newStatus]));
    }

    public function impersonate(Request $request, int $tenant): RedirectResponse
    {
        $model = Tenant::query()->findOrFail($tenant);

        $request->session()->put('impersonating_tenant_id', $model->id);
        $request->session()->forget('active_property_id');

        AuditLog::withoutGlobalScopes()->create([
            'tenant_id' => $model->id,
            'actor_id' => $request->user()->id,
            'impersonator_id' => $request->user()->id,
            'action' => 'platform.impersonation.started',
            'metadata' => ['tenant_slug' => $model->slug],
        ]);

        return redirect('/dashboard')->with('success', __('flash.impersonation_started', ['name' => $model->name]));
    }

    public function stopImpersonating(Request $request): RedirectResponse
    {
        $tenantId = $request->session()->get('impersonating_tenant_id');

        if ($tenantId !== null && Tenant::query()->whereKey($tenantId)->exists()) {
            AuditLog::withoutGlobalScopes()->create([
                'tenant_id' => (int) $tenantId,
                'actor_id' => $request->user()->id,
                'impersonator_id' => $request->user()->id,
                'action' => 'platform.impersonation.ended',
            ]);
        }

        $request->session()->forget(['impersonating_tenant_id', 'active_property_id']);

        return redirect('/admin')->with('success', __('flash.impersonation_stopped'));
    }
}

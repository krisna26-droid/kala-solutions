<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Property;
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

        /** @var TenantContext $ctx */
        $ctx = app(TenantContext::class);
        if ($user !== null && $ctx->hasTenant()) {
            $activeProperty = Property::query()->first();
        }

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                ] : null,
            ],
            'activeProperty' => $activeProperty ? [
                'id' => $activeProperty->id,
                'name' => $activeProperty->name,
                'code' => $activeProperty->code,
                'currency_code' => $activeProperty->currency_code,
                'timezone' => $activeProperty->timezone,
                'current_business_date' => $activeProperty->current_business_date->toDateString(),
            ] : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }
}

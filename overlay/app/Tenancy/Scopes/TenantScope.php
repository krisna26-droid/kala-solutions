<?php

declare(strict_types=1);

namespace App\Tenancy\Scopes;

use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

final class TenantScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        /** @var TenantContext $context */
        $context = app(TenantContext::class);

        if ($context->hasTenant()) {
            $builder->where($model->qualifyColumn('tenant_id'), $context->id());
            return;
        }

        // Fail-closed: if no TenantContext is active, return zero rows unless explicitly bypassed
        // via Model::withoutGlobalScope(TenantScope::class) in audited platform-admin routines.
        $builder->whereRaw('1 = 0');
    }
}

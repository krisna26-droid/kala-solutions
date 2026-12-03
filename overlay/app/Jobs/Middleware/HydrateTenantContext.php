<?php

declare(strict_types=1);

namespace App\Jobs\Middleware;

use App\Models\Tenant;
use App\Tenancy\TenantContext;
use Closure;

final class HydrateTenantContext
{
    public function handle(object $job, Closure $next): void
    {
        if (! property_exists($job, 'tenantId') || $job->tenantId === null) {
            throw new \RuntimeException(sprintf(
                'Tenant-scoped job %s must define a non-null public int $tenantId property.',
                $job::class
            ));
        }

        $tenant = Tenant::query()->findOrFail($job->tenantId);

        /** @var TenantContext $context */
        $context = app(TenantContext::class);
        $context->runAs($tenant, static fn () => $next($job));
    }
}

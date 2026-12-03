<?php

declare(strict_types=1);

namespace App\Tenancy;

use App\Models\Tenant;
use Spatie\Permission\PermissionRegistrar;

final class TenantContext
{
    private ?Tenant $tenant = null;

    public function set(?Tenant $tenant): void
    {
        $this->tenant = $tenant;

        if (app()->bound(PermissionRegistrar::class)) {
            app(PermissionRegistrar::class)->setPermissionsTeamId($tenant?->id);
        }
    }

    public function get(): ?Tenant
    {
        return $this->tenant;
    }

    public function id(): ?int
    {
        return $this->tenant?->id;
    }

    public function uuid(): ?string
    {
        return $this->tenant?->uuid;
    }

    public function hasTenant(): bool
    {
        return $this->tenant !== null;
    }

    public function clear(): void
    {
        $this->set(null);
    }

    /**
     * Execute a callback within an explicit tenant context and restore previous context afterward.
     *
     * @template T
     * @param callable(): T $callback
     * @return T
     */
    public function runAs(Tenant $tenant, callable $callback): mixed
    {
        $previous = $this->tenant;
        $this->set($tenant);

        try {
            return $callback();
        } finally {
            $this->set($previous);
        }
    }

    public function cacheKey(string $suffix): string
    {
        $uuid = $this->uuid() ?? throw new \RuntimeException('TenantContext is not initialized for cacheKey().');

        return sprintf('tenants:%s:%s', $uuid, ltrim($suffix, ':'));
    }

    public function storagePath(string $relativePath): string
    {
        $uuid = $this->uuid() ?? throw new \RuntimeException('TenantContext is not initialized for storagePath().');

        return sprintf('tenants/%s/%s', $uuid, ltrim($relativePath, '/'));
    }
}

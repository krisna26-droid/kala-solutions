<?php

namespace App\Broadcasting;

use App\Models\Property;
use App\Models\User;

class TapeChartChannelAuthorizer
{
    /**
     * Fail-closed authorization for private channel:
     * tenant.{tenantId}.property.{propertyId}.tape-chart
     */
    public function __invoke(User $user, int $tenantId, int $propertyId): bool
    {
        if (empty($user->tenant_id) || (int) $user->tenant_id !== $tenantId) {
            return false;
        }

        return Property::withoutGlobalScopes()
            ->where('id', $propertyId)
            ->where('tenant_id', $tenantId)
            ->exists();
    }
}

<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Models\User;
use App\Services\Security\RbacSetupService;
use Spatie\Permission\PermissionRegistrar;

/**
 * Staff need an explicit role: RBAC is fail-closed (a user without a role gets 403).
 */
trait GrantsRoles
{
    protected function grantRole(User $user, string $role = 'owner'): User
    {
        RbacSetupService::sync();

        $registrar = app(PermissionRegistrar::class);
        $previousTeamId = $registrar->getPermissionsTeamId();

        $registrar->setPermissionsTeamId($user->tenant_id);
        $user->assignRole($role);
        $registrar->setPermissionsTeamId($previousTeamId);

        $user->unsetRelation('roles')->unsetRelation('permissions');

        return $user;
    }
}

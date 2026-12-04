<?php

declare(strict_types=1);

namespace App\Services\Security;

use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RbacSetupService
{
    public const ROLE_MATRIX = [
        'owner' => [
            'view_dashboard',
            'manage_operations',
            'manage_guests',
            'manage_housekeeping',
            'manage_finance',
            'manage_rates',
            'manage_settings',
        ],
        'manager' => [
            'view_dashboard',
            'manage_operations',
            'manage_guests',
            'manage_housekeeping',
            'manage_finance',
            'manage_rates',
        ],
        'front_desk' => [
            'view_dashboard',
            'manage_operations',
            'manage_guests',
            'manage_housekeeping',
        ],
        'housekeeping' => [
            'view_dashboard',
            'manage_housekeeping',
        ],
        'finance' => [
            'view_dashboard',
            'manage_finance',
            'manage_rates',
        ],
    ];

    public static function sync(): void
    {
        $registrar = app(PermissionRegistrar::class);
        $previousTeamId = $registrar->getPermissionsTeamId();

        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();

        $allPermissions = array_unique(array_merge(...array_values(self::ROLE_MATRIX)));

        foreach ($allPermissions as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        foreach (self::ROLE_MATRIX as $roleName => $perms) {
            $role = Role::findOrCreate($roleName, 'web');
            $role->syncPermissions($perms);
        }

        $registrar->setPermissionsTeamId($previousTeamId);
    }
}

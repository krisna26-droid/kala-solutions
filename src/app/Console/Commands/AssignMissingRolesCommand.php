<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Security\RbacSetupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * One-off migration helper for fail-closed RBAC.
 *
 * Before fail-closed RBAC, a tenant user without any role had full access. Assigning
 * the owner role to those users keeps their current effective access exactly the same;
 * owners can then lower individual staff roles in Settings.
 */
class AssignMissingRolesCommand extends Command
{
    protected $signature = 'kala:assign-missing-roles
        {--dry-run : List affected users without changing anything}
        {--role=owner : Role to assign (owner, manager, front_desk, housekeeping, finance)}';

    protected $description = 'Assign a role to tenant staff that have none (they would be denied under fail-closed RBAC)';

    public function handle(PermissionRegistrar $registrar): int
    {
        $role = (string) $this->option('role');
        if (! array_key_exists($role, RbacSetupService::ROLE_MATRIX)) {
            $this->error("Unknown role [{$role}].");

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');

        $users = User::query()
            ->whereNotNull('tenant_id')
            ->where('is_platform_admin', false)
            ->whereNotExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from(config('permission.table_names.model_has_roles'))
                    ->whereColumn('model_id', 'users.id')
                    ->where('model_type', (new User)->getMorphClass())
                    ->whereColumn(config('permission.column_names.team_foreign_key'), 'users.tenant_id');
            })
            ->orderBy('tenant_id')
            ->orderBy('id')
            ->get(['id', 'tenant_id', 'name', 'email']);

        if ($users->isEmpty()) {
            $this->info('Every tenant user already has a role.');

            return self::SUCCESS;
        }

        $this->table(['user_id', 'tenant_id', 'name', 'email'], $users->map(fn (User $u) => [$u->id, $u->tenant_id, $u->name, $u->email])->all());

        if ($dryRun) {
            $this->warn("Dry run: {$users->count()} user(s) would receive the [{$role}] role.");

            return self::SUCCESS;
        }

        RbacSetupService::sync();

        foreach ($users as $user) {
            $registrar->setPermissionsTeamId($user->tenant_id);
            $user->assignRole($role);
        }
        $registrar->setPermissionsTeamId(null);
        $registrar->forgetCachedPermissions();

        $this->info("Assigned [{$role}] to {$users->count()} user(s).");

        return self::SUCCESS;
    }
}

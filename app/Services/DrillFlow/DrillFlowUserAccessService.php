<?php

namespace App\Services\DrillFlow;

use App\Models\User;
use InvalidArgumentException;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class DrillFlowUserAccessService
{
    /**
     * Incorporates an existing internal Torex CoreFlow user into DrillFlow
     * without altering password, CoreFlow status, or CoreFlow roles.
     *
     * @param  array<int, int|string>  $roleIds
     * @param  array<int, int|string>  $proyectoIds
     */
    public function incorporateExistingTorexUser(
        User $user,
        array $roleIds,
        bool $allProjects,
        array $proyectoIds = [],
    ): User {
        if (! $user->isInternalTorex()) {
            throw new InvalidArgumentException('Solo se puede incorporar personal interno de Torex.');
        }

        $user->update([
            'can_access_drillflow' => true,
            'df_all_projects' => $allProjects,
        ]);

        $validRoleIds = Role::query()
            ->where('ambito', 'drillflow_torex')
            ->whereIn('id', $roleIds)
            ->pluck('id')
            ->all();

        $user->roles()->syncWithoutDetaching($validRoleIds);

        if (! $allProjects) {
            $user->drillFlowProyectos()->sync($proyectoIds);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->unsetRelation('roles')->unsetRelation('drillFlowProyectos');

        return $user;
    }

    /**
     * Safely revokes DrillFlow access.
     * Shared Torex users keep CoreFlow access and CoreFlow roles untouched;
     * exclusive DrillFlow users (including contractors) are deactivated.
     */
    public function revokeDrillFlowAccess(User $user): void
    {
        if ($user->isInternalTorex() && (bool) $user->can_access_coreflow) {
            $drillFlowRoleIds = $user->roles()
                ->where('roles.ambito', 'drillflow_torex')
                ->pluck('roles.id')
                ->all();

            if (! empty($drillFlowRoleIds)) {
                $user->roles()->detach($drillFlowRoleIds);
            }

            $user->update([
                'can_access_drillflow' => false,
                'df_all_projects' => false,
            ]);
        } else {
            if ($user->isInternalTorex()) {
                $drillFlowRoleIds = $user->roles()
                    ->where('roles.ambito', 'drillflow_torex')
                    ->pluck('roles.id')
                    ->all();

                if (! empty($drillFlowRoleIds)) {
                    $user->roles()->detach($drillFlowRoleIds);
                }
            }

            $user->update([
                'is_active' => false,
                'can_access_drillflow' => false,
            ]);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $user->unsetRelation('roles');
    }
}

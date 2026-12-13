<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    public function up(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        $permissions = [
            'ValidateGaps:DrillHole',
            'ClearGapValidations:DrillHole',
        ];

        foreach ($permissions as $permissionName) {
            Permission::firstOrCreate([
                'name'       => $permissionName,
                'guard_name' => 'web',
            ]);
        }

        $targetRoles = Role::query()
            ->where('guard_name', 'web')
            ->whereIn('name', [
                'super_admin',
                'Admin CoreFlow',
                'Supervisor Coreshack',
                'Geólogo',
                'Geologo',
            ])
            ->get();

        foreach ($targetRoles as $role) {
            $role->givePermissionTo($permissions);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::query()
            ->where('guard_name', 'web')
            ->whereIn('name', [
                'ValidateGaps:DrillHole',
                'ClearGapValidations:DrillHole',
            ])
            ->get()
            ->each
            ->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};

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

        $permissionName = 'SaveWithIntervalOverlap:DrillHoleSample';

        Permission::firstOrCreate([
            'name'       => $permissionName,
            'guard_name' => 'web',
        ]);

        $targetRoles = Role::query()
            ->where('guard_name', 'web')
            ->whereIn('name', [
                'super_admin',
                'Admin CoreFlow',
                'Geólogo',
                'Geologo',
            ])
            ->get();

        foreach ($targetRoles as $role) {
            $role->givePermissionTo($permissionName);
        }

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }

    public function down(): void
    {
        app()[PermissionRegistrar::class]->forgetCachedPermissions();

        Permission::query()
            ->where('guard_name', 'web')
            ->where('name', 'SaveWithIntervalOverlap:DrillHoleSample')
            ->get()
            ->each
            ->delete();

        app()[PermissionRegistrar::class]->forgetCachedPermissions();
    }
};

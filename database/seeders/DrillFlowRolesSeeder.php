<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class DrillFlowRolesSeeder extends Seeder
{
    /**
     * Seed DrillFlow roles and ensure super_admin has global ambito.
     */
    public function run(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $rolesByAmbito = [
            config('filament-shield.super_admin.name', 'super_admin') => 'global',
            'DF Admin' => 'drillflow_torex',
            'DF Geologo' => 'drillflow_torex',
            'DF Consulta' => 'drillflow_torex',
            'DF Contratista' => 'drillflow_contractor',
            'DF Capturista' => 'drillflow_contractor',
        ];

        foreach ($rolesByAmbito as $name => $ambito) {
            Role::query()->updateOrCreate(
                [
                    'name' => $name,
                    'guard_name' => 'web',
                ],
                [
                    'ambito' => $ambito,
                ],
            );
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}

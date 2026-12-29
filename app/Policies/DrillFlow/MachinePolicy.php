<?php

declare(strict_types=1);

namespace App\Policies\DrillFlow;

use App\Models\DrillFlow\Machine;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class MachinePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->canAccessDrillFlow();
    }

    public function view(User $user, Machine $machine): bool
    {
        if ($user->isContractor()) {
            return $user->contractor_id === $machine->contractor_id;
        }

        return $user->canAccessDrillFlow();
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole([
            config('filament-shield.super_admin.name', 'super_admin'),
            'DF Admin',
            'DF Contratista',
            'DF Capturista',
        ]);
    }

    public function update(User $user, Machine $machine): bool
    {
        if ($user->hasAnyRole([config('filament-shield.super_admin.name', 'super_admin'), 'DF Admin'])) {
            return true;
        }

        return $user->isContractor()
            && $user->contractor_id === $machine->contractor_id
            && $user->hasAnyRole(['DF Contratista', 'DF Capturista']);
    }

    public function delete(User $user, Machine $machine): bool
    {
        return $user->hasAnyRole([
            config('filament-shield.super_admin.name', 'super_admin'),
            'DF Admin',
        ]);
    }
}

<?php

declare(strict_types=1);

namespace App\Policies\DrillFlow;

use App\Models\DrillFlow\DfDrillHole;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class DfDrillHolePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->canAccessDrillFlow();
    }

    public function view(User $user, DfDrillHole $hole): bool
    {
        if ($user->isContractor()) {
            return $hole->contractor_id === null || $hole->contractor_id === $user->contractor_id;
        }

        return $user->canAccessDrillFlow();
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole([
            config('filament-shield.super_admin.name', 'super_admin'),
            'DF Admin',
            'DF Geologo',
            'DF Contratista',
            'DF Capturista',
        ]);
    }

    public function update(User $user, DfDrillHole $hole): bool
    {
        if ($user->hasAnyRole([config('filament-shield.super_admin.name', 'super_admin'), 'DF Admin', 'DF Geologo'])) {
            return true;
        }

        return $user->isContractor()
            && $hole->contractor_id === $user->contractor_id
            && $user->hasAnyRole(['DF Contratista', 'DF Capturista']);
    }

    public function delete(User $user, DfDrillHole $hole): bool
    {
        return $user->hasAnyRole([
            config('filament-shield.super_admin.name', 'super_admin'),
            'DF Admin',
        ]);
    }
}

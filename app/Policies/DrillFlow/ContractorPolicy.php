<?php

declare(strict_types=1);

namespace App\Policies\DrillFlow;

use App\Models\DrillFlow\Contractor;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class ContractorPolicy
{
    use HandlesAuthorization;

    protected function canManage(AuthUser $authUser): bool
    {
        return $authUser->hasAnyRole([
            config('filament-shield.super_admin.name', 'super_admin'),
            'DF Admin',
        ]);
    }

    public function viewAny(AuthUser $authUser): bool
    {
        return $this->canManage($authUser);
    }

    public function view(AuthUser $authUser, Contractor $contractor): bool
    {
        return $this->canManage($authUser);
    }

    public function create(AuthUser $authUser): bool
    {
        return $this->canManage($authUser);
    }

    public function update(AuthUser $authUser, Contractor $contractor): bool
    {
        return $this->canManage($authUser);
    }

    public function delete(AuthUser $authUser, Contractor $contractor): bool
    {
        return $this->canManage($authUser);
    }
}

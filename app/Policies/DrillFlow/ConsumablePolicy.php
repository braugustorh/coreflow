<?php

declare(strict_types=1);

namespace App\Policies\DrillFlow;

use App\Models\DrillFlow\Consumable;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ConsumablePolicy
{
    use HandlesAuthorization;

    protected function isAdmin(User $user): bool
    {
        return $user->hasAnyRole([
            config('filament-shield.super_admin.name', 'super_admin'),
            'DF Admin',
        ]);
    }

    public function viewAny(User $user): bool
    {
        return $this->isAdmin($user);
    }

    public function view(User $user, Consumable $consumable): bool
    {
        return $this->isAdmin($user);
    }

    public function create(User $user): bool
    {
        return $this->isAdmin($user);
    }

    public function update(User $user, Consumable $consumable): bool
    {
        return $this->isAdmin($user);
    }

    public function delete(User $user, Consumable $consumable): bool
    {
        return $this->isAdmin($user);
    }
}

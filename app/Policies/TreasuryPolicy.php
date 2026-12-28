<?php

namespace App\Policies;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Regola comune ai dati della Tesoreria: li vede chi ha tesoreria.access, li cambia chi ha tesoreria.edit.
 */
abstract class TreasuryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canViewTreasury();
    }

    public function view(User $user, Model $model): bool
    {
        return $user->canViewTreasury();
    }

    public function create(User $user): bool
    {
        return $user->canEditTreasury();
    }

    public function update(User $user, Model $model): bool
    {
        return $user->canEditTreasury();
    }

    public function delete(User $user, Model $model): bool
    {
        return $user->canEditTreasury();
    }
}

<?php

namespace App\Policies;

use App\Models\BillingContact;
use App\Models\User;
use App\Support\Authorization\PermissionCatalog as P;

class BillingContactPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAccessInvoices();
    }

    public function view(User $user, BillingContact $contact): bool
    {
        return $user->canAccessInvoices();
    }

    public function create(User $user): bool
    {
        return $user->canEditInvoices();
    }

    public function update(User $user, BillingContact $contact): bool
    {
        return $user->canEditInvoices();
    }

    public function delete(User $user, BillingContact $contact): bool
    {
        return $user->hasAllAbilities(P::FATTURE_ACCESS, P::FATTURE_DELETE);
    }
}

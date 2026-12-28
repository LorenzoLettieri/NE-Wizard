<?php

namespace App\Policies;

use App\Models\Invoice;
use App\Models\User;
use App\Support\Authorization\PermissionCatalog as P;

class InvoicePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->canAccessInvoices();
    }

    public function view(User $user, Invoice $invoice): bool
    {
        return $user->canAccessInvoices();
    }

    public function create(User $user): bool
    {
        return $user->canEditInvoices();
    }

    public function update(User $user, Invoice $invoice): bool
    {
        return $user->canEditInvoices();
    }

    public function delete(User $user, Invoice $invoice): bool
    {
        return $user->hasAllAbilities(P::FATTURE_ACCESS, P::FATTURE_DELETE);
    }
}

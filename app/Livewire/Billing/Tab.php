<?php

namespace App\Livewire\Billing;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\ShowsNotice;
use App\Models\User;
use App\Support\Billing\BillingTab;
use Livewire\Component;

/**
 * Base delle schede della Fatturazione: ogni richiesta ricontrolla il permesso della scheda.
 */
abstract class Tab extends Component
{
    use AuthorizesComponentAccess;
    use ShowsNotice;

    abstract protected function tab(): BillingTab;

    protected function canAccessComponent(User $user): bool
    {
        return $this->tab()->isOpenTo($user);
    }

    protected function user(): User
    {
        return auth()->user();
    }
}

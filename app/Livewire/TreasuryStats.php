<?php

namespace App\Livewire;

use App\Domain\Treasury\CashAverages;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\BankTransfer;
use App\Models\ExpenseCategory;
use App\Models\User;
use App\Services\Treasury\AccountBalances;
use App\Services\Treasury\CashAnalysis;
use App\Support\Billing\BillingClock;
use Livewire\Component;

/**
 * Report dei costi: per quanto bastano i soldi, medie mensili, categorie e giorni di incasso.
 */
class TreasuryStats extends Component
{
    use AuthorizesComponentAccess;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canViewTreasury();
    }

    /** Segna o toglie un costo fisso: i conti della pagina si aggiornano subito */
    public function toggleFixed(string $name): void
    {
        abort_unless(auth()->user()->canEditTreasury(), 403);

        $category = ExpenseCategory::query()->where('name', $name)->firstOrFail();
        $category->update(['is_fixed_cost' => ! $category->is_fixed_cost]);
    }

    public function render(CashAnalysis $analysis, AccountBalances $balances)
    {
        $averages = $analysis->averages();
        $balance = $balances->total();
        $pending = BankTransfer::query()->pending()->where('count_in_forecast', true)->get();

        return view('livewire.treasury-stats', [
            'averages' => $averages,
            'balance' => $balance,
            'autonomy' => CashAverages::autonomyDays($balance['cents'], $averages->averageCosts),
            'fixedAutonomy' => CashAverages::autonomyDays($balance['cents'], $averages->averageFixedCosts),
            'pendingCents' => $pending->sum(fn (BankTransfer $transfer) => $transfer->cents()),
            'collection' => $analysis->collectionDays(BillingClock::today()->subYear()),
            'canEdit' => auth()->user()->canEditTreasury(),
        ]);
    }
}

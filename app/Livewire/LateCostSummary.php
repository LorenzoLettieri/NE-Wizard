<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\User;
use App\Services\Billing\LateCosts;
use App\Support\Billing\BillingClock;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Quanto costano i ritardi dei clienti, sotto lo scadenzario.
 */
#[On('invoice-payments-changed')]
class LateCostSummary extends Component
{
    use AuthorizesComponentAccess;

    private const ROWS = 15;

    public $year;

    public bool $showAll = false;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canAccessInvoices();
    }

    public function mount(): void
    {
        $this->year = BillingClock::today()->year;
    }

    public function render(LateCosts $costs)
    {
        $current = BillingClock::today()->year;
        $first = InvoiceDue::query()
            ->whereNotNull('due_on')
            ->whereHas('invoice', fn ($invoice) => $invoice->where('direction', Invoice::ISSUED))
            ->orderBy('due_on')->first()?->due_on->year ?? $current;
        $years = range($current, min($first, $current));
        $year = in_array((int) $this->year, $years, true) ? (int) $this->year : $current;
        $cost = $costs->forYear($year);
        $totals = $cost->totals();

        return view('livewire.late-cost-summary', [
            'years' => $years,
            'selectedYear' => $year,
            'cost' => $cost,
            'totals' => $totals,
            'inflationByState' => $totals['inflation'] === null ? null : [
                'unpaid' => array_sum(array_column(array_filter($cost->rows, fn (array $row) => ! $row['isPaid']), 'inflationCents')),
                'paid' => array_sum(array_column(array_filter($cost->rows, fn (array $row) => $row['isPaid']), 'inflationCents')),
            ],
            'rows' => $this->showAll ? $cost->rows : array_slice($cost->rows, 0, self::ROWS),
            'ratesOutdated' => $costs->rates()->isOutdated(BillingClock::today()),
            'canEditRates' => auth()->user()->canEditTreasury(),
        ]);
    }
}

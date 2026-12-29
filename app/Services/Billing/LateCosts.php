<?php

namespace App\Services\Billing;

use App\Domain\Billing\LateCost;
use App\Domain\Billing\LateDue;
use App\Models\InvoiceDue;
use App\Support\Billing\BillingClock;
use Illuminate\Support\Collection;

/**
 * Trova le fatture pagate o ancora da pagare dopo la scadenza.
 */
final class LateCosts
{
    /** @param  Collection<int, InvoiceDue>  $receivables  rate delle fatture emesse */
    public function __construct(private readonly Collection $receivables) {}

    /** @return list<LateDue> */
    public function late(): array
    {
        $today = BillingClock::today();

        return $this->withTerm()
            ->reject(fn (InvoiceDue $due) => $due->isCollected() && $due->collectedOn() === null)
            ->map(fn (InvoiceDue $due) => new LateDue($due->invoice->number, $due->invoice->counterparty_name, $due->netCents(), $due->due_on, $due->isCollected() ? $due->collectedOn() : null))
            ->filter(fn (LateDue $due) => $due->until($today)->gt($due->dueOn))
            ->values()->all();
    }

    /** Fatture segnate a mano come incassate: senza la data del bonifico il ritardo non si può contare */
    public function undatedCount(): int
    {
        return $this->withTerm()->filter(fn (InvoiceDue $due) => $due->isCollected() && $due->collectedOn() === null)->count();
    }

    public function forYear(int $year, int $inflation, int $lateInterest): LateCost
    {
        return new LateCost($this->late(), $inflation, $lateInterest, $year, BillingClock::today());
    }

    /** @return Collection<int, InvoiceDue> */
    private function withTerm(): Collection
    {
        return $this->receivables->filter(fn (InvoiceDue $due) => $due->due_on !== null && $due->netCents() > 0);
    }
}

<?php

namespace App\Services\Treasury;

use App\Domain\Treasury\CashForecast;
use App\Domain\Treasury\ForecastEntry;
use App\Models\BankTransfer;
use App\Models\BillingSetting;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\PlannedExpense;
use App\Models\RecurringExpense;
use App\Support\Billing\BillingClock;

/**
 * Raccoglie dal database ciò che serve alla previsione di cassa.
 */
final class CashForecaster
{
    public function __construct(private readonly PlannedSpending $planned, private readonly TransferTracking $transfers) {}

    public function forecast(): CashForecast
    {
        $dues = InvoiceDue::query()->open()
            ->whereHas('invoice', fn ($invoice) => $invoice->where('direction', Invoice::ISSUED))
            ->with(['invoice', 'payments'])
            ->get()->toBase()
            ->map(fn (InvoiceDue $due) => new ForecastEntry("Fattura {$due->invoice->number}, {$due->invoice->counterparty_name}", $due->residualCents(), $due->expected_on ?? $due->due_on));

        $planned = $this->planned->open()->where('is_counted', true)
            ->map(fn (PlannedExpense $expense) => new ForecastEntry("Spesa presunta, {$expense->description}", -$expense->cents(), $expense->planned_on));

        $transfers = $this->transfers->pending()->where('count_in_forecast', true)
            ->map(fn (BankTransfer $transfer) => new ForecastEntry("Bonifico in attesa, {$transfer->beneficiary_name}", -$transfer->cents(), $transfer->ordered_on));

        return new CashForecast(
            BillingSetting::current()->cashBalanceCents() ?? 0,
            $dues->all(),
            [...$this->recurring(), ...$planned, ...$transfers],
            BillingClock::today(),
        );
    }

    /** @return list<ForecastEntry>  una per ogni mese in cui la voce è attiva e non ancora pagata */
    private function recurring(): array
    {
        $entries = [];

        foreach (RecurringExpense::query()->with('months')->orderBy('id')->get() as $expense) {
            foreach (CashForecast::monthsFrom(BillingClock::today()) as $month) {
                if ($expense->isActiveIn($month) && ! $expense->isPaidIn($month)) {
                    $entries[] = new ForecastEntry($expense->label(), -$expense->cents(), $expense->dateIn($month));
                }
            }
        }

        return $entries;
    }
}

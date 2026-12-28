<?php

namespace App\Services\Treasury;

use App\Domain\Treasury\CashForecast;
use App\Domain\Treasury\ForecastEntry;
use App\Domain\Treasury\RecurringItem;
use App\Models\BankTransfer;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\PlannedExpense;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseMonth;
use App\Support\Billing\BillingClock;
use Illuminate\Support\Collection;

/**
 * Raccoglie dal database ciò che serve alla previsione di cassa.
 */
final class CashForecaster
{
    public function __construct(private readonly AccountBalances $balances) {}

    public function forecast(): CashForecast
    {
        $dues = InvoiceDue::query()->open()
            ->whereHas('invoice', fn ($invoice) => $invoice->where('direction', Invoice::ISSUED))
            ->with(['invoice', 'payments'])
            ->get()
            ->map(fn (InvoiceDue $due) => new ForecastEntry(
                ForecastEntry::DUE,
                $due->id,
                "Fattura {$due->invoice->number}, {$due->invoice->counterparty_name}",
                $due->residualCents(),
                $due->expected_on ?? $due->due_on,
            ));

        $planned = PlannedExpense::query()->pending()->where('is_counted', true)->get()
            ->map(fn (PlannedExpense $expense) => new ForecastEntry(ForecastEntry::PLANNED, $expense->id, $expense->description, -$expense->cents(), $expense->planned_on));

        $transfers = BankTransfer::query()->pending()->where('count_in_forecast', true)->get()
            ->map(fn (BankTransfer $transfer) => new ForecastEntry(ForecastEntry::TRANSFER, $transfer->id, "Bonifico in attesa a {$transfer->beneficiary_name}", -$transfer->cents(), $transfer->ordered_on));

        return new CashForecast(
            $this->balances->total()['cents'],
            $dues->all(),
            $planned->toBase()->merge($transfers)->all(),
            $this->recurring()->all(),
            BillingClock::today(),
        );
    }

    /** @return Collection<int, RecurringItem> */
    private function recurring(): Collection
    {
        return RecurringExpense::query()->with('months')->get()->toBase()->map(fn (RecurringExpense $expense) => new RecurringItem(
            $expense->id,
            $expense->name,
            $expense->cents(),
            $expense->day_of_month,
            $expense->active_from,
            $expense->active_until,
            $expense->months
                ->filter(fn (RecurringExpenseMonth $month) => $month->skipped || $month->isPaid())
                ->map(fn (RecurringExpenseMonth $month) => $month->month->format('Y-m'))
                ->values()
                ->all(),
        ));
    }
}

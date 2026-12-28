<?php

namespace App\Services\Billing;

use App\Domain\Billing\Cents;
use App\Domain\Billing\LateCost;
use App\Domain\Billing\LateDue;
use App\Domain\Billing\LateInterestRates;
use App\Models\BillingSetting;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\InvoicePayment;
use App\Models\LateInterestRate;
use App\Support\Billing\BillingClock;

/**
 * Raccoglie dal database ciò che serve al costo dei ritardi dei clienti.
 */
final class LateCosts
{
    public function rates(): LateInterestRates
    {
        return new LateInterestRates(LateInterestRate::query()->get()
            ->mapWithKeys(fn (LateInterestRate $rate) => [$rate->valid_from->toDateString() => Cents::from($rate->rate)])
            ->all());
    }

    public function forYear(int $year): LateCost
    {
        $today = BillingClock::today();
        $inflation = BillingSetting::current()->inflation_rate;

        $dues = InvoiceDue::query()
            ->whereNotNull('due_on')
            ->where('due_on', '<', min("{$year}-12-31", $today->toDateString()))
            ->whereHas('invoice', fn ($invoice) => $invoice->where('direction', Invoice::ISSUED))
            // Basta un giorno di ritardo nell'anno: le rate saldate in tempo o prima dell'anno non servono
            ->where(fn ($due) => $due->open()->orWhereHas('payments', fn ($payment) => $payment
                ->whereNull('paid_on')
                ->orWhere(fn ($late) => $late->whereColumn('paid_on', '>', 'invoice_dues.due_on')->where('paid_on', '>=', "{$year}-01-01"))))
            ->with(['invoice', 'payments'])
            ->get()
            ->map(fn (InvoiceDue $due) => new LateDue(
                $due->invoice_id,
                $due->invoice->number,
                $due->invoice->counterparty_name,
                Cents::from($due->amount),
                $due->due_on,
                $due->payments->map(fn (InvoicePayment $payment) => ['on' => $payment->paid_on, 'cents' => Cents::from($payment->amount)])->all(),
            ))
            ->all();

        return new LateCost($dues, $this->rates(), $inflation === null ? null : Cents::from($inflation), $year, $today);
    }
}

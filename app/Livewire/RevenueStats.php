<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Domain\Billing\RevenueDocument;
use App\Domain\Billing\RevenueReport;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Support\Billing\BillingClock;
use Livewire\Component;

class RevenueStats extends Component
{
    use AuthorizesComponentAccess;

    public $year;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canAccessInvoices();
    }

    public function mount(): void
    {
        $this->year = BillingClock::today()->year;
    }

    public function render()
    {
        $year = min(max((int) $this->year, 2000), 2100);
        $from = "{$year}-01-01";
        $to = "{$year}-12-31";

        $documents = Invoice::query()
            ->where('direction', Invoice::ISSUED)
            ->whereBetween('issued_on', [$from, $to])
            ->with('contact:id,name')
            ->get()
            ->map(fn (Invoice $invoice) => new RevenueDocument(
                number: $invoice->number,
                issuedOn: $invoice->issued_on,
                clientId: $invoice->billing_contact_id,
                clientName: $invoice->contact->name,
                taxableCents: $invoice->taxable_amount === null ? null : $invoice->signedCents('taxable_amount'),
                vatCents: $invoice->signedCents('vat_amount'),
                totalCents: $invoice->signedCents('total_amount'),
            ))
            ->all();

        // Una nota di credito riduce il fatturato, non è un incasso
        $payments = InvoicePayment::query()
            ->where('source', '!=', InvoicePayment::SOURCE_CREDIT_NOTE)
            ->whereHas('due.invoice', fn ($invoice) => $invoice->where('direction', Invoice::ISSUED));

        $undated = (clone $payments)
            ->whereNull('paid_on')
            ->whereHas('due.invoice', fn ($invoice) => $invoice->whereBetween('issued_on', [$from, $to]))
            ->get();

        $report = new RevenueReport(
            $year,
            $documents,
            $payments->whereBetween('paid_on', [$from, $to])->get()
                ->map(fn (InvoicePayment $payment) => [$payment->paid_on, Cents::from($payment->amount)])
                ->all(),
            BillingClock::today(),
        );

        return view('livewire.revenue-stats', [
            'selectedYear' => $year,
            'years' => $this->years(),
            'totals' => $report->totals(),
            'months' => $report->months(),
            'clients' => $report->clients(),
            'emptyMonths' => $report->emptyMonths(),
            'missingNumbers' => $report->missingNumbers(),
            'withoutTaxable' => $report->documentsWithoutTaxable(),
            'undatedCount' => $undated->count(),
            'undatedCents' => $undated->sum(fn (InvoicePayment $payment) => Cents::from($payment->amount)),
        ]);
    }

    /** @return list<int> */
    private function years(): array
    {
        $current = BillingClock::today()->year;
        $first = Invoice::where('direction', Invoice::ISSUED)->orderBy('issued_on')->first()?->issued_on->year ?? $current;

        return range($current, min($first, $current));
    }
}

<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Domain\Billing\RevenueDocument;
use App\Domain\Billing\RevenueReport;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Services\Treasury\CashAnalysis;
use App\Support\Billing\BillingClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Component;

class RevenueStats extends Component
{
    use AuthorizesComponentAccess;

    public $year;

    /** Mese (1-12) di cui si vedono le fatture */
    public $month = null;

    /** Tipo di costo di cui si vedono i movimenti */
    public $category = '';

    protected function canAccessComponent(User $user): bool
    {
        return $user->canAccessInvoices();
    }

    public function mount(): void
    {
        $this->year = BillingClock::today()->year;
    }

    public function updatedYear(): void
    {
        $this->reset(['month', 'category']);
    }

    public function showMonth(int $month): void
    {
        $this->month = $month;
    }

    public function showCosts(string $category): void
    {
        $this->category = $category;
    }

    public function closeDetails(): void
    {
        $this->reset(['month', 'category']);
    }

    public function render(CashAnalysis $analysis)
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
            'monthInvoices' => $this->monthInvoices($year),
            // I costi mostrano anche gli stipendi: arrivano solo a chi può vedere la tesoreria
            'costs' => auth()->user()->canViewTreasury() ? $this->costs($analysis, $year) : null,
        ]);
    }

    /** @return Collection<int, Invoice> */
    private function monthInvoices(int $year): Collection
    {
        $month = is_numeric($this->month) ? (int) $this->month : 0;

        if ($month < 1 || $month > 12) {
            return collect();
        }

        $from = CarbonImmutable::create($year, $month);

        return Invoice::query()
            ->where('direction', Invoice::ISSUED)
            ->whereBetween('issued_on', [$from->toDateString(), $from->endOfMonth()->toDateString()])
            ->with(['dues.payments', 'creditApplications'])
            ->orderBy('issued_on')->orderBy('id')
            ->get();
    }

    /**
     * Costi dell'anno letti dalle uscite del conto, senza giri tra conti propri e senza investimenti.
     *
     * @return array<string, mixed>
     */
    private function costs(CashAnalysis $analysis, int $year): array
    {
        $from = CarbonImmutable::create($year);
        $to = $from->endOfYear()->startOfDay();
        $all = $analysis->breakdown($from, $to);
        $breakdown = $analysis->breakdown($from, $to, withInvestments: false);
        $months = array_map(fn (int $month) => sprintf('%d-%02d', $year, $month), range(1, 12));
        $last = $analysis->coverage()[1] ?? null;
        $category = is_string($this->category) ? $this->category : '';
        $isKnown = in_array($category, array_column($breakdown->categories, 'name'), true);

        return [
            'breakdown' => $breakdown,
            'months' => array_map(fn (string $month) => $breakdown->months[$month]['costs'] ?? 0, $months),
            'investments' => $all->costs - $breakdown->costs,
            'bankIncome' => $all->income,
            'lastOn' => $last?->year === $year ? $last : ($breakdown->isEmpty() ? null : $to),
            // Un mese già finito senza nemmeno un movimento è quasi sempre un estratto conto non caricato
            'missingMonths' => array_keys(array_filter($months, fn (string $month) => array_sum($all->months[$month] ?? []) === 0 && CarbonImmutable::parse($month.'-01')->endOfMonth()->lt(BillingClock::today()))),
            'category' => $isKnown ? $category : '',
            'transactions' => $isKnown ? $analysis->costsIn($category, $from, $to) : collect(),
        ];
    }

    /** @return list<int> */
    private function years(): array
    {
        $current = BillingClock::today()->year;
        $first = Invoice::where('direction', Invoice::ISSUED)->orderBy('issued_on')->first()?->issued_on->year ?? $current;

        if (auth()->user()->canViewTreasury()) {
            $first = min($first, BankTransaction::query()->orderBy('booked_on')->first(['id', 'booked_on'])?->booked_on->year ?? $current);
        }

        return range($current, min($first, $current));
    }
}

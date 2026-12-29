<?php

namespace App\Livewire\Billing;

use App\Domain\Billing\RevenueDocument;
use App\Domain\Billing\RevenueReport;
use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Services\Treasury\CashAnalysis;
use App\Support\Billing\BillingClock;
use App\Support\Billing\BillingTab;
use App\Support\Billing\Wording;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Session;

/**
 * Scheda "Fatturato e costi": un anno alla volta. Il fatturato viene dalle fatture emesse, i costi dalle uscite del conto.
 */
class YearTab extends Tab
{
    #[Session]
    public string $year = '';

    /** Tipo di costo aperto nella finestra di dettaglio */
    #[Locked]
    public ?string $category = null;

    protected function tab(): BillingTab
    {
        return BillingTab::Year;
    }

    public function updatedYear(): void
    {
        $this->category = null;
    }

    public function openCategory(?string $category): void
    {
        $this->category = $category;
    }

    /** Fatture vere: quelle aggiunte in "Scadenze fatture" non hanno l'IVA */
    private function invoices()
    {
        return Invoice::query()->where('direction', Invoice::ISSUED)->where('source', '!=', Invoice::SOURCE_SCHEDULE);
    }

    /** @return list<string>  dal più recente */
    private function years(bool $withBank): array
    {
        $dates = $this->invoices()->pluck('issued_on')
            ->merge($withBank ? BankTransaction::query()->distinct()->pluck('booked_on') : [])
            ->map(fn (CarbonImmutable $date) => $date->format('Y'));

        return $dates->push(BillingClock::today()->format('Y'))->unique()->sortDesc()->values()->all();
    }

    private function revenue(string $year): RevenueReport
    {
        return new RevenueReport($this->invoices()->whereBetween('issued_on', ["{$year}-01-01", "{$year}-12-31"])->orderBy('issued_on')->get()->toBase()
            ->map(fn (Invoice $invoice) => new RevenueDocument(
                $invoice->number,
                $invoice->issued_on,
                $invoice->signedCents('taxable_amount'),
                $invoice->signedCents('vat_amount'),
                $invoice->signedCents('total_amount'),
                $invoice->isCreditNote(),
            ))->all());
    }

    /**
     * @param  list<string>  $months
     * @param  Collection<int, BankTransaction>|null  $transactions
     * @return list<string>
     */
    private function warnings(string $year, array $months, RevenueReport $revenue, ?Collection $transactions): array
    {
        $names = fn (array $missing): string => implode(', ', array_map(Wording::monthName(...), $missing));
        $warnings = [];

        if ($revenue->isEmpty()) {
            $warnings[] = "Il fatturato {$year} non si può ancora calcolare: mancano le fatture emesse. Caricale da «Importa» o inseriscile in «Emesse».";
        } else {
            $empty = array_diff($months, array_keys($revenue->months));

            if ($empty !== []) {
                $warnings[] = "Mesi senza fatture emesse: {$names($empty)}. Se ne avevi fatte, il fatturato è incompleto.";
            }

            foreach ($revenue->missingNumbers() as $numbers) {
                $warnings[] = 'Nella numerazione '.(count($numbers) === 1 ? 'manca la fattura' : 'mancano '.count($numbers).' fatture').': '.Wording::some($numbers).'.';
            }
        }

        if ($transactions !== null) {
            // Anche un giro tra conti propri dimostra che quel mese è stato caricato
            $loaded = BankTransaction::query()->whereBetween('booked_on', ["{$year}-01-01", "{$year}-12-31"])->pluck('booked_on')->map(fn (CarbonImmutable $date) => $date->format('Y-m'))->unique()->all();
            $empty = array_diff($months, $loaded);

            if ($empty !== []) {
                $warnings[] = "Mancano i movimenti della banca di: {$names($empty)}. Costi e incassi sono incompleti.";
            }
        }

        $scheduled = Invoice::query()->where('direction', Invoice::ISSUED)->where('source', Invoice::SOURCE_SCHEDULE)
            ->whereBetween('issued_on', ["{$year}-01-01", "{$year}-12-31"])->count();

        if ($scheduled > 0) {
            $warnings[] = "Non contate: {$scheduled} fatture aggiunte a mano in «Scadenze fatture», perché non hanno l'IVA. Inseriscile in «Emesse».";
        }

        return $warnings;
    }

    /** @return array<string, mixed>  incassi e costi mostrano anche gli stipendi: solo per chi vede la tesoreria */
    private function bank(Collection $transactions): array
    {
        [$investments, $others] = $transactions->partition(CashAnalysis::isInvestment(...));
        $costs = $others->reject(fn (BankTransaction $transaction) => $transaction->isIncoming())->values();
        $incoming = $transactions->filter(fn (BankTransaction $transaction) => $transaction->isIncoming());

        return [
            'costs' => CashAnalysis::breakdown($costs),
            'invested' => -$investments->reject(fn (BankTransaction $transaction) => $transaction->isIncoming())->sum(fn (BankTransaction $transaction) => $transaction->cents()),
            'collected' => $incoming->sum(fn (BankTransaction $transaction) => $transaction->cents()),
            'collectedCount' => $incoming->count(),
            'collectedMonths' => $incoming->groupBy(fn (BankTransaction $transaction) => $transaction->booked_on->format('Y-m'))
                ->map(fn (Collection $month) => $month->sum(fn (BankTransaction $transaction) => $transaction->cents()))->all(),
            'lastOn' => $transactions->max('booked_on'),
            'categoryTransactions' => $this->category === null ? new Collection
                : $costs->filter(fn (BankTransaction $transaction) => CashAnalysis::categoryOf($transaction) === $this->category)->reverse()->values(),
        ];
    }

    public function render()
    {
        $withBank = $this->user()->canViewTreasury();
        $years = $this->years($withBank);
        $today = BillingClock::today();
        $this->year = in_array($this->year, $years, true) ? $this->year : $today->format('Y');
        $lastMonth = $this->year === $today->format('Y') ? $today->month : 12;
        $months = array_map(fn (int $month) => sprintf('%s-%02d', $this->year, $month), range(1, $lastMonth));
        $revenue = $this->revenue($this->year);
        $transactions = $withBank ? app(CashAnalysis::class)->movements(CarbonImmutable::parse("{$this->year}-01-01"), CarbonImmutable::parse("{$this->year}-12-31")) : null;

        return view('livewire.billing.year-tab', [
            'years' => $years,
            'months' => $months,
            'revenue' => $revenue,
            'warnings' => $this->warnings($this->year, $months, $revenue, $transactions),
            'bank' => $transactions === null ? null : $this->bank($transactions),
        ]);
    }
}

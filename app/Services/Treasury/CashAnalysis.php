<?php

namespace App\Services\Treasury;

use App\Domain\Treasury\CashAverages;
use App\Domain\Treasury\CashMovement;
use App\Domain\Treasury\CostBreakdown;
use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Raccoglie dal database ciò che serve alle medie e ai giorni di incasso.
 */
final class CashAnalysis
{
    public function averages(): CashAverages
    {
        $coverage = $this->coverage();

        if ($coverage === null) {
            return new CashAverages([], null);
        }

        $movements = $this->transactions()
            // Un mese in più dei dodici: l'ultimo può essere incompleto
            ->where('booked_on', '>=', $coverage[1]->startOfMonth()->subMonths(12)->toDateString())
            ->get()
            ->reject(fn (BankTransaction $transaction) => $transaction->category?->is_investment);

        return new CashAverages($this->cashMovements($movements), $coverage);
    }

    /** @return array{CarbonImmutable, CarbonImmutable}|null  primo e ultimo movimento caricato */
    public function coverage(): ?array
    {
        $first = BankTransaction::query()->orderBy('booked_on')->first(['id', 'booked_on'])?->booked_on;
        $last = BankTransaction::query()->orderByDesc('booked_on')->first(['id', 'booked_on'])?->booked_on;

        return $first === null ? null : [$first, $last];
    }

    /** Entrate e uscite di un periodo. Gli investimenti sono uscite dal conto ma non costi */
    public function breakdown(CarbonImmutable $from, CarbonImmutable $to, bool $withInvestments = true): CostBreakdown
    {
        $transactions = $this->transactions()->whereBetween('booked_on', [$from->toDateString(), $to->toDateString()])->get()
            ->reject(fn (BankTransaction $transaction) => ! $withInvestments && $transaction->category?->is_investment);

        return new CostBreakdown($this->cashMovements($transactions));
    }

    /** @return Collection<int, BankTransaction>  uscite di una categoria, dalla più recente */
    public function costsIn(string $category, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return $this->transactions()->outgoing()
            ->whereBetween('booked_on', [$from->toDateString(), $to->toDateString()])
            ->when(
                $category === CostBreakdown::NO_CATEGORY,
                fn (Builder $query) => $query->whereNull('expense_category_id'),
                fn (Builder $query) => $query->whereRelation('category', 'name', $category),
            )
            ->orderByDesc('booked_on')->orderByDesc('id')
            ->get();
    }

    /** I giri tra conti propri non sono né incassi né spese */
    private function transactions(): Builder
    {
        return BankTransaction::query()->where('is_internal_transfer', false)->with('category');
    }

    /**
     * @param  Collection<int, BankTransaction>  $transactions
     * @return list<CashMovement>
     */
    private function cashMovements(Collection $transactions): array
    {
        return $transactions->toBase()->map(fn (BankTransaction $transaction) => new CashMovement(
            $transaction->booked_on,
            $transaction->cents(),
            $transaction->category?->name,
            (bool) $transaction->category?->is_fixed_cost,
        ))->values()->all();
    }

    /**
     * Giorni tra la data della fattura e l'incasso, solo dove c'è un movimento abbinato.
     *
     * @return array{average: ?int, payments: int, clients: list<array{name: string, payments: int, average: int}>}
     */
    public function collectionDays(CarbonImmutable $from): array
    {
        $days = InvoicePayment::query()
            ->where('source', InvoicePayment::SOURCE_BANK)
            ->where('paid_on', '>=', $from->toDateString())
            ->whereHas('due.invoice', fn ($invoice) => $invoice->where('direction', Invoice::ISSUED))
            ->with('due.invoice.contact:id,name')
            ->get()
            ->map(fn (InvoicePayment $payment) => [
                'client' => $payment->due->invoice->contact->name,
                // Un acconto può arrivare prima della fattura
                'days' => max((int) $payment->due->invoice->issued_on->diffInDays($payment->paid_on), 0),
            ])
            ->toBase();

        return [
            'average' => $days->isEmpty() ? null : (int) round($days->avg('days')),
            'payments' => $days->count(),
            'clients' => $days->groupBy('client')
                ->map(fn ($rows, string $name) => ['name' => $name, 'payments' => $rows->count(), 'average' => (int) round($rows->avg('days'))])
                ->sortByDesc('average')
                ->values()
                ->all(),
        ];
    }
}

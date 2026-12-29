<?php

namespace App\Services\Treasury;

use App\Domain\Treasury\CashAverages;
use App\Domain\Treasury\CashMovement;
use App\Domain\Treasury\CostBreakdown;
use App\Models\BankTransaction;
use App\Models\ExpenseCategory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Entrate e uscite del conto per tipo di spesa. I giri tra conti propri non sono né incassi né spese.
 */
final class CashAnalysis
{
    /** Un'uscita collegata a un bonifico archiviato è un pagamento a una persona, qualunque cosa scriva la banca */
    private const TRANSFER_CATEGORY = 'Collaboratori e fornitori';

    public function __construct(private readonly TransferTracking $transfers) {}

    /** Medie degli ultimi dodici mesi completi. I fondi comuni sono un investimento, non un costo */
    public function averages(): CashAverages
    {
        $coverage = $this->transfers->coverage();

        if ($coverage === null) {
            return new CashAverages([], null);
        }

        // Un mese in più dei dodici: l'ultimo può essere incompleto
        $movements = $this->movements($coverage[1]->startOfMonth()->subMonths(12), $coverage[1])
            ->reject(fn (BankTransaction $transaction) => self::isInvestment($transaction));

        return new CashAverages(self::cashMovements($movements), $coverage, ExpenseCategory::query()->where('is_fixed_cost', true)->pluck('name')->all());
    }

    /** @return Collection<int, BankTransaction>  dal più vecchio */
    public function movements(CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        return BankTransaction::query()->where('is_internal_transfer', false)
            ->whereBetween('booked_on', [$from->toDateString(), $to->toDateString()])
            ->with(['category', 'transfer:id,bank_transaction_id'])
            ->orderBy('booked_on')->orderBy('id')
            ->get()->toBase();
    }

    /**
     * Di quanto sale o scende il conto in un mese medio, investimenti compresi.
     *
     * @param  list<string>  $months  Y-m
     */
    public function monthlyTrend(array $months): int
    {
        if ($months === []) {
            return 0;
        }

        $total = $this->movements(CarbonImmutable::parse(min($months).'-01'), CarbonImmutable::parse(max($months).'-01')->endOfMonth())
            ->sum(fn (BankTransaction $transaction) => $transaction->cents());

        return (int) round($total / count($months));
    }

    /** @param  Collection<int, BankTransaction>  $transactions */
    public static function breakdown(Collection $transactions): CostBreakdown
    {
        return new CostBreakdown(self::cashMovements($transactions));
    }

    public static function categoryOf(BankTransaction $transaction): string
    {
        return $transaction->transfer !== null ? self::TRANSFER_CATEGORY : ($transaction->category?->name ?? CostBreakdown::NO_CATEGORY);
    }

    public static function isInvestment(BankTransaction $transaction): bool
    {
        return $transaction->transfer === null && $transaction->category?->is_investment === true;
    }

    /**
     * @param  Collection<int, BankTransaction>  $transactions
     * @return list<CashMovement>
     */
    private static function cashMovements(Collection $transactions): array
    {
        return $transactions->map(fn (BankTransaction $transaction) => new CashMovement(
            $transaction->booked_on,
            $transaction->cents(),
            $transaction->isIncoming() ? null : self::categoryOf($transaction),
        ))->values()->all();
    }
}

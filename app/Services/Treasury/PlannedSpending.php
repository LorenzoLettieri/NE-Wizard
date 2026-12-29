<?php

namespace App\Services\Treasury;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\PartyName;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\PlannedExpense;
use App\Support\Billing\BillingClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Spese presunte ancora da pagare. Una spesa sparisce da sola quando arriva la sua ricevuta o il movimento
 * della banca, purché caricati dopo averla scritta.
 */
final class PlannedSpending
{
    private const MAX_DAYS = 20;

    /** @var Collection<int, PlannedExpense>|null */
    private ?Collection $open = null;

    /** @return Collection<int, PlannedExpense>  per data */
    public function open(): Collection
    {
        if ($this->open !== null) {
            return $this->open;
        }

        $expenses = PlannedExpense::query()->orderBy('planned_on')->orderBy('id')->get()->toBase();
        $amounts = $expenses->map(fn (PlannedExpense $expense) => $expense->cents())->unique();
        $transfers = $expenses->isEmpty() ? collect() : BankTransfer::query()->whereIn('amount', $amounts->map(Cents::toDecimal(...)))->get();
        $movements = $expenses->isEmpty() ? collect() : BankTransaction::query()->whereIn('amount', $amounts->map(fn (int $cents) => Cents::toDecimal(-$cents)))->get();

        return $this->open = $expenses->reject(fn (PlannedExpense $expense) => $this->isDone($expense, $transfers, $movements))->values();
    }

    /** @return Collection<int, PlannedExpense>  una spesa con la data passata conta come se uscisse oggi */
    public function inMonth(CarbonImmutable $month): Collection
    {
        $today = BillingClock::today();

        return $this->open()->filter(fn (PlannedExpense $expense) => $expense->planned_on->max($today)->isSameMonth($month))->values();
    }

    /**
     * @param  Collection<int, BankTransfer>  $transfers
     * @param  Collection<int, BankTransaction>  $movements
     */
    private function isDone(PlannedExpense $expense, Collection $transfers, Collection $movements): bool
    {
        $isNear = fn (CarbonImmutable $day) => abs($expense->planned_on->diffInDays($day)) <= self::MAX_DAYS;

        if ($transfers->contains(fn (BankTransfer $transfer) => $transfer->created_at->gt($expense->created_at) && $transfer->cents() === $expense->cents()
            && $isNear($transfer->ordered_on) && PartyName::same($transfer->beneficiary_name, $expense->description))) {
            return true;
        }

        return $movements->contains(fn (BankTransaction $movement) => $movement->created_at->gt($expense->created_at) && $movement->cents() === -$expense->cents()
            && $isNear($movement->booked_on) && PartyName::longWordsAppearIn($movement->description, $expense->description));
    }
}

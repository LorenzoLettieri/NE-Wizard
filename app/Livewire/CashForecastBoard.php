<?php

namespace App\Livewire;

use App\Domain\Treasury\CashForecast;
use App\Domain\Treasury\ForecastEntry;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\PlannedExpense;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseMonth;
use App\Models\User;
use App\Services\Treasury\AccountBalances;
use App\Services\Treasury\CashForecaster;
use App\Services\Treasury\TransactionMatching;
use App\Support\Billing\BillingClock;
use Carbon\CarbonImmutable;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Previsione di cassa: saldo giorno per giorno nel mese in corso e nei tre successivi.
 */
#[On('cash-forecast-changed')]
class CashForecastBoard extends Component
{
    use AuthorizesComponentAccess;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canViewTreasury();
    }

    /** Solo quel mese: negli altri la voce resta */
    public function skipMonth(int $id, string $month): void
    {
        $this->recurring($id)->monthState($this->month($month))->update(['skipped' => true]);
        $this->saved('Voce saltata per questo mese.');
    }

    public function markPaid(int $id, string $month): void
    {
        $this->recurring($id)->monthState($this->month($month))->update(['paid' => true, 'skipped' => false]);
        $this->saved('Voce segnata come pagata.');
    }

    /** Riporta la voce nella previsione. Se è legata a un movimento si scollega dalla pagina dei movimenti */
    public function restoreMonth(int $id, string $month): void
    {
        $this->recurring($id)->monthState($this->month($month))->update(['skipped' => false, 'paid' => false]);
        $this->saved('Voce riportata nella previsione.');
    }

    /** Da quel mese in poi la voce non c'è più; i mesi precedenti non cambiano */
    public function endFrom(int $id, string $month): void
    {
        $this->recurring($id)->update(['active_until' => $this->month($month)->subMonth()]);
        $this->saved('Voce terminata.');
    }

    public function excludePlanned(int $id): void
    {
        $expense = PlannedExpense::findOrFail($id);
        $this->authorize('update', $expense);
        $expense->update(['is_counted' => false]);
        $this->saved('Spesa esclusa dalla previsione.');
    }

    private function recurring(int $id): RecurringExpense
    {
        $expense = RecurringExpense::findOrFail($id);
        $this->authorize('update', $expense);

        return $expense;
    }

    private function month(string $month): CarbonImmutable
    {
        abort_unless(preg_match('/^20\d\d-(0[1-9]|1[0-2])$/', $month) === 1, 404);

        return CarbonImmutable::parse($month.'-01');
    }

    private function saved(string $message): void
    {
        $this->dispatch('recurring-expenses-changed');
        $this->dispatch('notify', message: $message, type: 'success');
    }

    public function render(CashForecaster $forecaster, AccountBalances $balances, TransactionMatching $matching)
    {
        $forecast = $forecaster->forecast();
        $horizon = BillingClock::today()->startOfMonth()->addMonths(CashForecast::MONTHS)->subDay();

        $payables = InvoiceDue::query()->open()->with('payments')
            ->whereHas('invoice', fn ($invoice) => $invoice->where('direction', Invoice::RECEIVED))
            ->where(fn ($due) => $due->whereNull('due_on')->orWhere('due_on', '<=', $horizon->toDateString()))
            ->get();

        return view('livewire.cash-forecast-board', [
            'forecast' => $forecast,
            'balance' => $balances->total(),
            'chart' => $this->chart($forecast),
            'settled' => $this->settledMonths(),
            'canEdit' => auth()->user()->canEditTreasury(),
            'unconfirmedTransfers' => count($matching->transferProposals()),
            'unconfirmedExpenses' => $this->countedTwice($matching->expenseProposals()),
            'payableCount' => $payables->count(),
            'payableCents' => $payables->sum(fn (InvoiceDue $due) => $due->residualCents()),
        ]);
    }

    /**
     * Spese che la previsione conta ancora anche se un movimento sembra averle già pagate.
     *
     * @param  array<int, array{recurring: ?RecurringExpense, planned: ?PlannedExpense, on: CarbonImmutable}>  $proposals
     */
    private function countedTwice(array $proposals): int
    {
        return count(array_filter($proposals, fn (array $proposal) => $proposal['planned'] !== null
            ? $proposal['planned']->is_counted
            : $proposal['on']->isSameMonth(BillingClock::today())));
    }

    /**
     * Voci ricorrenti saltate o pagate nei mesi mostrati, per poterle rimettere.
     *
     * @return array<string, list<RecurringExpenseMonth>>  per mese Y-m
     */
    private function settledMonths(): array
    {
        $from = BillingClock::today()->startOfMonth();

        return RecurringExpenseMonth::query()->with('expense')
            ->whereBetween('month', [$from->toDateString(), $from->addMonths(CashForecast::MONTHS - 1)->toDateString()])
            ->get()
            ->filter(fn (RecurringExpenseMonth $state) => ($state->skipped || $state->isPaid()) && $state->expense->isActiveIn($state->month))
            ->sortBy('expense.name')
            ->groupBy(fn (RecurringExpenseMonth $state) => $state->month->format('Y-m'))
            ->map(fn ($states) => $states->values()->all())
            ->all();
    }

    /** @return array<string, mixed>|null  saldo alla fine di ogni giorno, così le distanze tra le date sono quelle vere */
    private function chart(CashForecast $forecast): ?array
    {
        if ($forecast->balanceCents === null) {
            return null;
        }

        $changes = [];

        foreach ($forecast->months as $month) {
            foreach ($month->rows as $row) {
                $changes[$row['entry']->on->toDateString()] = $row['balance'];
            }
        }

        if ($changes === []) {
            return null;
        }

        $today = BillingClock::today();
        $end = $today->startOfMonth()->addMonths(CashForecast::MONTHS);
        $balance = $forecast->balanceCents;
        $categories = $data = [];

        for ($day = $today; $day->lt($end); $day = $day->addDay()) {
            $balance = $changes[$day->toDateString()] ?? $balance;
            $categories[] = $day->format('d/m');
            $data[] = $balance / 100;
        }

        return [
            'type' => 'line',
            'categories' => $categories,
            'series' => [['name' => 'Saldo previsto', 'data' => $data]],
            'zeroLine' => true,
        ];
    }

    public static function kindLabel(ForecastEntry $entry): string
    {
        return match ($entry->kind) {
            ForecastEntry::DUE => 'Incasso atteso',
            ForecastEntry::RECURRING => 'Ogni mese',
            ForecastEntry::PLANNED => 'Spesa presunta',
            default => 'Bonifico',
        };
    }
}

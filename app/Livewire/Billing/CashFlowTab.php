<?php

namespace App\Livewire\Billing;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\CashForecast;
use App\Domain\Treasury\ForecastMonth;
use App\Domain\Treasury\PartyName;
use App\Livewire\Concerns\ChoosesForecastMonth;
use App\Models\BankTransfer;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\PlannedExpense;
use App\Models\RecurringExpense;
use App\Services\Treasury\AccountBalances;
use App\Services\Treasury\CashForecaster;
use App\Services\Treasury\PlannedSpending;
use App\Services\Treasury\TransferTracking;
use App\Support\Billing\BillingClock;
use App\Support\Billing\BillingTab;
use App\Support\Billing\Wording;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;

/**
 * Scheda "Entrate e uscite": quanto resta sul conto alla fine del mese.
 */
class CashFlowTab extends Tab
{
    use ChoosesForecastMonth;

    private const MAX_ROWS = 50;

    /** Come è scritta nella casella, anche se non è un numero */
    public string $balance = '';

    /** @var list<array{key: int, id: ?int, is_counted: bool, description: string, amount: string, planned_on: string}>|null  righe di "Spese presunte" */
    public ?array $expenses = null;

    /** Riga in cui mettere il cursore appena compare */
    #[Locked]
    public int $focusKey = 0;

    /** @var list<string> */
    #[Locked]
    public array $expenseErrors = [];

    protected function tab(): BillingTab
    {
        return BillingTab::CashFlow;
    }

    public function mount(): void
    {
        $this->balance = Cents::short(BillingSetting::current()->cashBalanceCents());
    }

    public function updatedBalance(): void
    {
        $this->authorizeEdit();
        $this->saveBalance(Cents::typed($this->balance), BillingClock::today());
    }

    /** Prende il saldo dai movimenti della banca */
    public function useBankBalance(AccountBalances $balances): void
    {
        $this->authorizeEdit();
        $bank = $balances->fromBank();

        if ($bank !== null) {
            $this->saveBalance($bank['cents'], $bank['on']);
            $this->balance = Cents::plain($bank['cents']);
        }
    }

    public function openExpenses(PlannedSpending $planned): void
    {
        $this->authorizeEdit();
        $this->expenses = [];
        $this->expenseErrors = [];

        foreach ($planned->inMonth($this->chosenMonth()) as $expense) {
            $this->expenses[] = [
                'key' => count($this->expenses) + 1,
                'id' => $expense->id,
                'is_counted' => $expense->is_counted,
                'description' => $expense->description,
                'amount' => Cents::plain($expense->cents()),
                'planned_on' => $expense->planned_on->toDateString(),
            ];
        }

        $this->focusKey = count($this->expenses) + 1;

        do {
            $this->expenses[] = $this->emptyRow();
        } while (count($this->expenses) < 3);
    }

    public function addExpense(): void
    {
        if ($this->expenses !== null && count($this->expenses) < self::MAX_ROWS) {
            $row = $this->emptyRow();
            $this->focusKey = $row['key'];
            $this->expenses[] = $row;
        }
    }

    public function removeExpense(int $index): void
    {
        unset($this->expenses[$index]);
        $this->expenses = array_values($this->expenses ?? []) ?: [$this->emptyRow()];
    }

    public function closeExpenses(): void
    {
        $this->reset(['expenses', 'expenseErrors']);
    }

    public function saveExpenses(PlannedSpending $planned): void
    {
        $this->authorizeEdit();

        if ($this->expenses === null) {
            return;
        }

        $month = $this->chosenMonth();
        $current = $planned->inMonth($month)->keyBy('id');
        $rows = [];
        $this->expenseErrors = [];

        foreach (array_values($this->expenses) as $index => $row) {
            $description = trim((string) ($row['description'] ?? ''));
            $amount = trim((string) ($row['amount'] ?? ''));

            if ($description === '' && $amount === '') {
                continue;
            }

            $expense = $current->get((int) ($row['id'] ?? 0));
            $cents = Cents::typed($amount);
            $on = Wording::typedDate($row['planned_on'] ?? null);
            // Una spesa già passata e non ancora uscita tiene la sua data
            $isDateKept = $on !== null && $expense?->planned_on->equalTo($on);
            $line = 'Riga '.($index + 1);

            if ($description === '' || mb_strlen($description) > 80) {
                $this->expenseErrors[] = $description === '' ? "{$line}: scrivi la descrizione." : "{$line}: la descrizione è troppo lunga.";
            }

            if ($cents === null || $cents <= 0) {
                $this->expenseErrors[] = "{$line}: importo non valido.";
            }

            if ($on === null || $on->gt($month->endOfMonth()) || ($on->lt($month) && ! $isDateKept)) {
                $this->expenseErrors[] = "{$line}: la data deve essere in ".Wording::month($month).'.';
            }

            $rows[] = [$expense, ['description' => $description, 'amount' => Cents::toDecimal($cents ?? 0), 'planned_on' => $on, 'is_counted' => (bool) ($row['is_counted'] ?? false)]];
        }

        if ($this->expenseErrors !== []) {
            return;
        }

        DB::transaction(function () use ($rows, $current): void {
            $kept = [];

            foreach ($rows as [$expense, $values]) {
                $expense === null ? PlannedExpense::create($values) : $expense->update($values);
                $kept[] = $expense?->id;
            }

            PlannedExpense::query()->whereKey($current->keys()->diff($kept)->all())->delete();
        });

        $this->closeExpenses();
        $this->say('Spese presunte salvate: '.count($rows).'.');
    }

    private function saveBalance(?int $cents, CarbonImmutable $on): void
    {
        BillingSetting::current()->update([
            'cash_balance' => $cents === null ? null : Cents::toDecimal($cents),
            'cash_balance_on' => $cents === null ? null : $on,
        ]);
    }

    private function authorizeEdit(): void
    {
        abort_unless($this->user()->canEditTreasury(), 403);
    }

    private function emptyRow(): array
    {
        return [
            'key' => max([0, ...array_column($this->expenses ?? [], 'key')]) + 1,
            'id' => null,
            'is_counted' => true,
            'description' => '',
            'amount' => '',
            'planned_on' => $this->chosenMonth()->endOfMonth()->toDateString(),
        ];
    }

    /** @return list<string> */
    private function warnings(ForecastMonth $month, CashForecast $forecast, BillingSetting $settings): array
    {
        $warnings = [];

        if (trim($this->balance) === '') {
            $warnings[] = 'Scrivi la giacenza del conto: finché manca, la proiezione parte da zero.';
        } elseif (Cents::typed($this->balance) === null) {
            $warnings[] = 'La giacenza non è un numero valido: ora è contata come zero.';
        } elseif ($settings->cash_balance_on?->equalTo(BillingClock::today()) === false) {
            $warnings[] = 'Giacenza aggiornata il '.Wording::date($settings->cash_balance_on).': controlla che sia ancora giusta.';
        }

        foreach (RecurringExpense::query()->with('months')->orderBy('id')->get() as $expense) {
            if ($expense->isActiveIn($month->month) && $expense->cents() <= 0) {
                $warnings[] = 'Importo mancante o non valido: '.($expense->name ?: 'voce senza nome').'.';
            }
        }

        [$lowest, $lowestOn] = $month->lowest();

        if ($lowest < 0) {
            $from = $month->negativeFrom();
            $warnings[] = ($from ? 'Il conto va sotto zero dal '.Wording::date($from) : 'Il conto parte già sotto zero')
                .'. Punto più basso: '.Cents::format($lowest).($lowestOn ? ' il '.Wording::date($lowestOn) : '').'.';
        }

        if ($forecast->overdue !== []) {
            $warnings[] = 'Non contate, perché già scadute: '.count($forecast->overdue).' fatture per '.Cents::format(CashForecast::total($forecast->overdue))
                .'. Se le aspetti, aggiorna la data in «Scadenze fatture».';
        }

        if ($forecast->undated !== []) {
            $warnings[] = 'Non contate, perché senza scadenza: '.count($forecast->undated).' fatture per '.Cents::format(CashForecast::total($forecast->undated)).'.';
        }

        return $warnings;
    }

    /** Spese che sembrano già contate da un'altra parte @return list<string> */
    private function doubleCounts(CarbonImmutable $month): array
    {
        $rows = array_filter($this->expenses ?? [], fn (array $row) => ($row['is_counted'] ?? false) && trim((string) ($row['description'] ?? '')) !== '');

        if ($rows === []) {
            return [];
        }

        $transfers = app(TransferTracking::class)->pending()->where('count_in_forecast', true);
        $recurring = RecurringExpense::query()->with('months')->orderBy('id')->get()
            ->filter(fn (RecurringExpense $expense) => $expense->isActiveIn($month) && ! $expense->isPaidIn($month));
        $warnings = [];

        foreach ($rows as $row) {
            $cents = Cents::typed($row['amount'] ?? null) ?? 0;

            if ($transfers->contains(fn (BankTransfer $transfer) => $transfer->cents() === $cents && PartyName::same($transfer->beneficiary_name, $row['description']))) {
                $warnings[] = "{$row['description']}: c'è già un bonifico in attesa con lo stesso importo, lo conteresti due volte.";
            }

            $same = $recurring->first(fn (RecurringExpense $expense) => PartyName::shareWords($row['description'], $expense->name));

            if ($same !== null) {
                $warnings[] = "{$row['description']}: in «Voci ricorrenti» è già attiva «{$same->name}» (".Cents::format($same->cents()).'). Se è la stessa spesa, togli lì il flag.';
            }
        }

        return $warnings;
    }

    public function render()
    {
        $month = $this->chosenMonth();
        $forecast = app(CashForecaster::class)->forecast();
        $forecastMonth = $forecast->months[$month->format('Y-m')];
        $settings = BillingSetting::current();
        $bank = app(AccountBalances::class)->fromBank();

        return view('livewire.billing.cash-flow-tab', [
            'monthOptions' => $this->monthOptions(),
            'chosen' => $month,
            'isCurrentMonth' => $month->isSameMonth(BillingClock::today()),
            'forecast' => $forecastMonth,
            'warnings' => $this->warnings($forecastMonth, $forecast, $settings),
            'balanceOn' => $settings->cash_balance_on,
            'bankBalance' => $bank !== null && $bank['cents'] !== Cents::typed($this->balance) ? $bank : null,
            'plannedCount' => app(PlannedSpending::class)->inMonth($month)->count(),
            'canEdit' => $this->user()->canEditTreasury(),
            'payees' => $this->expenses === null ? [] : BillingContact::query()->where('role', '!=', 'cliente')->orderBy('name')->pluck('name'),
            'expensesTotal' => array_sum(array_map(fn (array $row) => ($row['is_counted'] ?? false) ? (Cents::typed($row['amount'] ?? null) ?? 0) : 0, $this->expenses ?? [])),
            'doubleCounts' => $this->doubleCounts($month),
        ]);
    }
}

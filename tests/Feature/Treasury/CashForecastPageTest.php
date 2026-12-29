<?php

namespace Tests\Feature\Treasury;

use App\Livewire\BankTransactionForm;
use App\Livewire\CashForecastBoard;
use App\Livewire\MatchProposals;
use App\Livewire\PlannedExpensesManager;
use App\Livewire\RecurringExpensesManager;
use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Models\PlannedExpense;
use App\Models\RecurringExpense;
use App\Services\Billing\BillingException;
use App\Services\Treasury\CashForecaster;
use App\Services\Treasury\TransactionMatching;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\BuildsInvoices;

class CashForecastPageTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-02-10 09:00:00');
        CarbonImmutable::setTestNow('2026-02-10 09:00:00');
    }

    public function test_page_and_actions_follow_the_permissions(): void
    {
        $rent = $this->recurring();
        $planned = PlannedExpense::create(['description' => 'Notaio', 'amount' => '300.00', 'planned_on' => '2026-03-01']);
        $reader = $this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS);

        $this->actingAs($this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT))->get(route('tesoreria.previsione'))->assertForbidden();
        $this->actingAs($reader)->get(route('tesoreria.previsione'))->assertOk()->assertSee('Affitto')->assertDontSee('Aggiungi voce')->assertDontSee('Salta questo mese');
        $this->actingAs($this->admin())->get(route('tesoreria.previsione'))->assertOk()->assertSee('Aggiungi voce')->assertSee('Salta questo mese');

        Livewire::actingAs($reader)->test(CashForecastBoard::class)->call('skipMonth', $rent->id, '2026-03')->assertForbidden();
        Livewire::actingAs($reader)->test(CashForecastBoard::class)->call('endFrom', $rent->id, '2026-03')->assertForbidden();
        Livewire::actingAs($reader)->test(CashForecastBoard::class)->call('excludePlanned', $planned->id)->assertForbidden();

        foreach ([RecurringExpensesManager::class, PlannedExpensesManager::class] as $component) {
            Livewire::actingAs($reader)->test($component)->assertForbidden();
        }

        $this->assertSame(0, $rent->months()->count());
        $this->assertNull($rent->refresh()->active_until);
    }

    /** Caso che il pacchetto sbaglia: saltare marzo toglieva la voce anche da aprile in poi */
    public function test_skipping_march_leaves_april_and_can_be_undone(): void
    {
        $rent = $this->recurring();
        $board = Livewire::actingAs($this->admin())->test(CashForecastBoard::class)->call('skipMonth', $rent->id, '2026-03')->assertSee('saltata questo mese');
        $this->assertSame(['2026-02', '2026-04', '2026-05'], $this->monthsWith('Affitto'));

        $board->call('restoreMonth', $rent->id, '2026-03');
        $this->assertSame(['2026-02', '2026-03', '2026-04', '2026-05'], $this->monthsWith('Affitto'));

        $board->call('endFrom', $rent->id, '2026-04');
        $this->assertSame(['2026-02', '2026-03'], $this->monthsWith('Affitto'));

        $board->call('markPaid', $rent->id, '2026-02')->assertSee('già pagata');
        $this->assertSame(['2026-03'], $this->monthsWith('Affitto'));

        $board->call('skipMonth', $rent->id, '2026-13')->assertNotFound();
    }

    public function test_the_board_explains_what_is_missing_from_the_balance(): void
    {
        $this->invoice(['number' => 'SCADUTA', 'dues' => [$this->line(100000, '2026-01-31')]]);
        $this->invoice(['number' => 'FUTURA', 'dues' => [$this->line(100000, '2026-03-31')]]);
        $this->invoice(['number' => 'FORNITORE', 'direction' => Invoice::RECEIVED, 'dues' => [$this->line(100000, '2026-03-15')]]);
        $board = Livewire::actingAs($this->admin())->test(CashForecastBoard::class)->assertSee('Il saldo del conto non è noto')->assertSee('1 incasso scaduto')->assertSee('fatture ricevute da pagare');

        $this->account()->update(['manual_balance' => '500.00', 'manual_balance_on' => '2026-02-09']);
        $this->recurring();
        $board->dispatch('cash-forecast-changed')->assertDontSee('non è noto')->assertSee('sotto zero il 05/03/2026');

        $months = app(CashForecaster::class)->forecast()->months;
        $this->assertSame([10000, 70000], [$months[0]->closingCents, $months[1]->closingCents]);
    }

    public function test_recurring_expenses_are_managed_from_the_page(): void
    {
        $manager = Livewire::actingAs($this->admin())->test(RecurringExpensesManager::class)->call('create')->assertSet('active_from', '2026-02')
            ->set(['name' => 'Stipendi', 'amount' => '1500.50', 'day_of_month' => 31, 'active_until' => '2026-01'])->call('save')->assertHasErrors('active_until')
            ->set('active_until', '')->call('save')->assertHasNoErrors()->assertDispatched('cash-forecast-changed')->assertSet('isEditing', false);

        $expense = RecurringExpense::sole();
        $this->assertSame([150050, 31, '2026-02-01', null], [$expense->cents(), $expense->day_of_month, $expense->active_from->toDateString(), $expense->active_until]);
        $this->assertSame('2026-02-28', app(CashForecaster::class)->forecast()->months[0]->rows[0]['entry']->on->toDateString());

        $manager->call('edit', $expense->id)->assertSet('active_from', '2026-02')->set('active_until', '2026-03')->call('save')->assertHasNoErrors();
        $this->assertSame(['2026-02', '2026-03'], $this->monthsWith('Stipendi'));
        $manager->call('delete', $expense->id);
        $this->assertSame(0, RecurringExpense::count());
    }

    public function test_planned_expenses_can_be_left_out(): void
    {
        $manager = Livewire::actingAs($this->admin())->test(PlannedExpensesManager::class)->call('create')
            ->set(['description' => 'Portatile', 'amount' => '0', 'planned_on' => '2026-04-20'])->call('save')->assertHasErrors('amount')
            ->set('amount', '900')->call('save')->assertHasNoErrors();
        $expense = PlannedExpense::sole();
        $this->assertSame(['2026-04'], $this->monthsWith('Portatile'));

        $manager->call('toggle', $expense->id);
        $this->assertSame([], $this->monthsWith('Portatile'));
        $manager->call('toggle', $expense->id);
        Livewire::actingAs($this->admin())->test(CashForecastBoard::class)->call('excludePlanned', $expense->id);
        $this->assertFalse($expense->refresh()->is_counted);
    }

    public function test_a_movement_pays_a_recurring_expense_only_in_its_month(): void
    {
        $rent = $this->recurring();
        $transaction = $this->transaction(-41000, '2026-02-04');

        Livewire::actingAs($this->admin())->test(BankTransactionForm::class)->call('open', $transaction->id)
            ->assertSet('expense_month', '2026-02')->set('expense_key', "r{$rent->id}")->call('linkExpense')->assertHasNoErrors()->assertSee('Spesa prevista collegata');

        $this->assertSame(['2026-03', '2026-04', '2026-05'], $this->monthsWith('Affitto'));
        $this->assertSame(0, BankTransaction::query()->unlinked()->count());

        // Un movimento già usato non paga altro
        $due = $this->invoice(['direction' => Invoice::RECEIVED, 'totalCents' => 41000])->dues->sole();
        $this->assertRefused(fn () => $this->matching()->match($transaction->refresh(), [$due->id => 41000]));
        $this->assertRefused(fn () => $this->matching()->linkRecurring($rent, CarbonImmutable::parse('2026-03-01'), $transaction));
        $this->assertRefused(fn () => $this->matching()->linkRecurring($rent, CarbonImmutable::parse('2026-02-01'), $this->transaction(-40000, '2026-02-05')));

        Livewire::actingAs($this->admin())->test(BankTransactionForm::class)->call('open', $transaction->id)
            ->set('is_internal_transfer', true)->call('saveDetails')->assertHasErrors()->call('unlinkExpense');
        $this->assertCount(4, $this->monthsWith('Affitto'));
    }

    public function test_deleting_the_statement_puts_the_expense_back_in_the_forecast(): void
    {
        $planned = PlannedExpense::create(['description' => 'Notaio', 'amount' => '300.00', 'planned_on' => '2026-02-20']);
        $transaction = $this->transaction(-30000, '2026-02-09');
        $this->matching()->linkPlanned($planned, $transaction);
        $this->assertSame([], $this->monthsWith('Notaio'));

        $transaction->statement->delete();
        $this->assertSame(['2026-02'], $this->monthsWith('Notaio'));
    }

    public function test_income_never_pays_an_expense(): void
    {
        $this->assertRefused(fn () => $this->matching()->linkRecurring($this->recurring(), CarbonImmutable::parse('2026-02-01'), $this->transaction(40000)));
    }

    public function test_expenses_are_proposed_only_when_the_amount_points_to_one(): void
    {
        $rent = $this->recurring();
        PlannedExpense::create(['description' => 'Notaio', 'amount' => '300.00', 'planned_on' => '2026-02-08']);
        $rentPaid = $this->transaction(-40000, '2026-02-05');
        $notary = $this->transaction(-30000, '2026-02-09');
        $far = $this->transaction(-30000, '2026-01-05');

        $proposals = $this->matching()->expenseProposals();
        $this->assertEqualsCanonicalizing([$rentPaid->id, $notary->id], array_keys($proposals));
        Livewire::actingAs($this->admin())->test(CashForecastBoard::class)->assertSee('2 spese previste sembrano già uscite');

        Livewire::actingAs($this->admin())->test(MatchProposals::class)->assertSee('Voce ricorrente: Affitto')
            ->set('selected', ["s{$rentPaid->id}", "s{$far->id}"])->call('confirm')->assertDispatched('bank-transactions-changed');
        $this->assertSame($rentPaid->id, $rent->months()->sole()->bank_transaction_id);

        // Due spese uguali: nessuna proposta, decide la persona
        PlannedExpense::create(['description' => 'Commercialista', 'amount' => '300.00', 'planned_on' => '2026-02-08']);
        $this->assertSame([], $this->matching()->expenseProposals());
    }

    private function recurring(): RecurringExpense
    {
        return RecurringExpense::create(['name' => 'Affitto', 'amount' => '400.00', 'day_of_month' => 5, 'active_from' => '2026-01-01'])->refresh();
    }

    private function matching(): TransactionMatching
    {
        return app(TransactionMatching::class);
    }

    /** @return list<string>  mesi della previsione che contengono la voce */
    private function monthsWith(string $label): array
    {
        $found = [];

        foreach (app(CashForecaster::class)->forecast()->months as $month) {
            foreach ($month->rows as $row) {
                if ($row['entry']->label === $label) {
                    $found[] = $month->month->format('Y-m');
                }
            }
        }

        return $found;
    }

    private function assertRefused(callable $action): void
    {
        try {
            $action();
        } catch (BillingException) {
            $this->addToAssertionCount(1);

            return;
        }

        $this->fail('L\'operazione doveva essere rifiutata.');
    }

    public function test_a_planned_expense_already_in_the_forecast_is_reported(): void
    {
        $this->transfer(70000, '2026-12-20', ['beneficiary_name' => 'Mario Rossi']);
        \App\Models\RecurringExpense::create(['name' => 'Affitto ufficio', 'amount' => '800', 'day_of_month' => 5, 'active_from' => '2026-01-01', 'active_until' => '2027-01-01']);
        $expense = fn (string $description, string $amount, string $day) => \App\Models\PlannedExpense::create(['description' => $description, 'amount' => $amount, 'planned_on' => $day])->id;
        $transfer = $expense('Compenso Mario Rossi', '700', '2026-12-30');
        $rent = $expense('Affitto', '750', '2027-01-10');
        $expense('Compenso Mario Rossi', '650', '2026-12-30');
        $expense('Affitto', '750', '2027-02-10');
        $page = Livewire::actingAs($this->admin())->test(PlannedExpensesManager::class);

        $this->assertSame([$transfer, $rent], array_keys($page->viewData('doubles')));
        $page->call('toggle', $transfer);
        $this->assertSame([$rent], array_keys($page->viewData('doubles')));
    }
}

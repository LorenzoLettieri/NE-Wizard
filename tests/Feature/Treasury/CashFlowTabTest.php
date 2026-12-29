<?php

namespace Tests\Feature\Treasury;

use App\Livewire\Billing\CashFlowTab;
use App\Livewire\Billing\RecurringTab;
use App\Models\BillingSetting;
use App\Models\Invoice;
use App\Models\PlannedExpense;
use App\Models\RecurringExpense;
use App\Services\Treasury\CashForecaster;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\BuildsInvoices;

/** "Entrate e uscite" e "Voci ricorrenti". Oggi è il 10/02/2026 */
class CashFlowTabTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-02-10 09:00:00');
        CarbonImmutable::setTestNow('2026-02-10 09:00:00');
        $this->actingAs($this->admin());
    }

    public function test_the_month_starts_from_the_cash_and_continues_in_the_next(): void
    {
        $this->invoice(['number' => 'SCADUTA', 'issuedOn' => CarbonImmutable::parse('2026-01-01'), 'dues' => [$this->line(100000, '2026-01-31')]]);
        $this->invoice(['number' => 'FUTURA', 'issuedOn' => CarbonImmutable::parse('2026-01-01'), 'dues' => [$this->line(100000, '2026-03-31')]]);
        $this->invoice(['number' => 'FORNITORE', 'direction' => Invoice::RECEIVED, 'issuedOn' => CarbonImmutable::parse('2026-01-01'), 'dues' => [$this->line(100000, '2026-02-15')]]);
        $this->recurring();

        $this->tab()->assertSee('Scrivi la giacenza del conto')->set('balance', '500')->assertDontSee('Scrivi la giacenza');
        $tab = $this->tab()
            ->assertSeeInOrder(['Giacenza oggi', "500,00\u{00A0}€", 'Uscite previste', "400,00\u{00A0}€", 'Saldo previsto al 28/02/2026', "100,00\u{00A0}€"])
            ->assertSee('Non contate, perché già scadute: 1 fatture')->assertDontSee('FORNITORE');
        $this->assertSame(['500.00', '2026-02-10'], [BillingSetting::current()->cash_balance, BillingSetting::current()->cash_balance_on->toDateString()]);

        $tab->set('month', '2026-03')->assertSee('Saldo previsto a inizio mese')->assertSee('FUTURA')
            ->assertSee('Il conto va sotto zero dal 05/03/2026')->assertSee("Punto più basso: -300,00\u{00A0}€ il 05/03/2026")
            ->set('month', '2030-01')->assertSet('month', '2026-02');
    }

    public function test_the_balance_of_the_bank_can_be_used(): void
    {
        $statement = $this->statement(attributes: ['closing_balance' => '700.00', 'closing_on' => '2026-02-05']);
        $this->transaction(-10000, '2026-02-07', statement: $statement);

        $this->tab()->assertSee("Dai movimenti della banca il saldo al 07/02/2026 è 600,00\u{00A0}€")
            ->call('useBankBalance')->assertSet('balance', '600,00')->assertDontSee('Usa questo')->assertSee('Giacenza aggiornata il 07/02/2026');

        $this->tab()->set('balance', 'abc')->assertSee('La giacenza non è un numero valido');
        $this->assertNull(BillingSetting::current()->cash_balance);
    }

    public function test_planned_expenses_are_written_in_one_window(): void
    {
        $tab = $this->tab()->call('openExpenses')->assertCount('expenses', 3)
            ->set('expenses.0.description', 'Portatile')->set('expenses.0.amount', '0')
            ->set('expenses.1.amount', '5')->set('expenses.1.planned_on', '2026-03-01')
            ->call('saveExpenses')
            ->assertSee('Riga 1: importo non valido.')->assertSee('Riga 2: scrivi la descrizione.')->assertSee('Riga 2: la data deve essere in febbraio 2026.');
        $this->assertSame(0, PlannedExpense::count());

        $tab->set('expenses.0.amount', '900')->call('removeExpense', 1)->call('addExpense')
            ->set('expenses.1.description', 'Notaio')->set('expenses.1.amount', '100')->set('expenses.1.planned_on', '2026-02-20')->set('expenses.1.is_counted', false)
            ->assertSee("Totale contato: 900,00\u{00A0}€")
            ->call('saveExpenses')->assertSee('Spese presunte salvate: 2.')->assertSee('Spese presunte (2)');
        $this->assertSame(['2026-02' => ['Spesa presunta, Portatile']], $this->forecastLabels());

        // Togliere la riga elimina la spesa
        $tab->call('openExpenses')->call('removeExpense', 0)->call('saveExpenses');
        $this->assertSame(1, PlannedExpense::count());
    }

    public function test_a_planned_expense_disappears_when_it_is_paid(): void
    {
        PlannedExpense::create(['description' => 'Mario Rossi', 'amount' => '300.00', 'planned_on' => '2026-02-20']);
        PlannedExpense::create(['description' => 'Notaio Verdi', 'amount' => '200.00', 'planned_on' => '2026-02-20']);
        $this->assertCount(2, $this->forecastLabels()['2026-02']);

        Carbon::setTestNow('2026-02-12 09:00:00');
        CarbonImmutable::setTestNow('2026-02-12 09:00:00');
        $this->transfer(30000, '2026-02-12');
        $this->transaction(-20000, '2026-02-11', 'VS DISP NOTAIO VERDI SALDO');

        // Resta solo il bonifico archiviato, che deve ancora uscire
        $this->assertSame(['2026-02' => ['Bonifico in attesa, Mario Rossi']], $this->forecastLabels());
    }

    public function test_an_expense_counted_twice_is_reported(): void
    {
        $this->transaction(-100, '2026-02-01');
        $this->transfer(70000, '2026-02-20');
        RecurringExpense::create(['name' => 'Affitto ufficio', 'amount' => '800']);

        $this->tab()->call('openExpenses')
            ->set('expenses.0.description', 'Compenso')->set('expenses.0.amount', '700')->assertDontSee('lo conteresti due volte')
            ->set('expenses.0.description', 'MARIO ROSSI')->assertSee("c'è già un bonifico in attesa con lo stesso importo, lo conteresti due volte.")
            ->set('expenses.1.description', 'Affitto')->set('expenses.1.amount', '750')->assertSee('in «Voci ricorrenti» è già attiva «Affitto ufficio»')
            ->set('expenses.1.is_counted', false)->assertDontSee('Affitto ufficio» (');
    }

    public function test_recurring_items_are_edited_in_the_table(): void
    {
        $tab = Livewire::test(RecurringTab::class)->call('add');
        $id = RecurringExpense::sole()->id;
        $tab->assertSet('newId', $id)->call('rename', $id, ' Stipendi ')->call('setAmount', $id, '1.500,50')->call('setDay', $id, '31')
            ->assertSee("Attive 1 su 1: 1.500,50\u{00A0}€");

        $expense = RecurringExpense::sole();
        $this->assertSame(['Stipendi', 150050, 31], [$expense->name, $expense->cents(), $expense->day_of_month]);
        $this->assertSame('2026-02-28', $expense->dateIn(CarbonImmutable::parse('2026-02-01'))->toDateString());

        foreach ([['rename', 'Stipendi'], ['setAmount', ''], ['setAmount', '10'], ['setDay', '31'], ['setActive', true], ['setPaid', true]] as [$action, $value]) {
            $tab->call($action, $id, $value)->assertDispatched('expense-saved', id: $id);
        }

        $tab->call('setAmount', $id, 'abc')->assertNotDispatched('expense-saved')->assertSee('non è un numero valido, per ora non è contato')->call('setDay', $id, '40');
        $this->assertSame([null, 31], [$expense->refresh()->amount, $expense->day_of_month]);

        $tab->call('askDelete', $id)->assertSee('Eliminare «Stipendi»?')->call('delete');
        $this->assertSame(0, RecurringExpense::count());
    }

    /** Come nel pacchetto, una voce tolta da un mese resta tolta finché non si rimette */
    public function test_the_active_flag_holds_until_it_changes_again(): void
    {
        $rent = $this->recurring();
        $tab = Livewire::test(RecurringTab::class)->set('month', '2026-03')->call('setActive', $rent->id, false);
        $this->assertSame(['2026-02'], $this->monthsWithRent());

        $tab->set('month', '2026-04')->call('setActive', $rent->id, true);
        $this->assertSame(['2026-02', '2026-04', '2026-05'], $this->monthsWithRent());

        $tab->set('month', '2026-02')->call('setPaid', $rent->id, true)->assertSee("di cui già pagati 400,00\u{00A0}€");
        $this->assertSame(['2026-04', '2026-05'], $this->monthsWithRent());

        // Il mese scelto vale anche in "Entrate e uscite"
        $tab->set('month', '2026-05');
        $this->tab()->assertSet('month', '2026-05');
    }

    public function test_readers_only_look(): void
    {
        $rent = $this->recurring();
        $reader = $this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS);
        $cash = fn () => Livewire::actingAs($reader)->test(CashFlowTab::class);
        $recurring = fn () => Livewire::actingAs($reader)->test(RecurringTab::class);

        $cash()->assertOk()->assertSee('Affitto')->assertDontSee('Spese presunte');
        $cash()->set('balance', '1')->assertForbidden();
        $cash()->call('openExpenses')->assertForbidden();
        $cash()->call('saveExpenses')->assertForbidden();
        $cash()->call('useBankBalance')->assertForbidden();
        $recurring()->assertOk()->assertDontSee('Aggiungi voce');
        $recurring()->call('add')->assertForbidden();
        $recurring()->call('setActive', $rent->id, false)->assertForbidden();
        $recurring()->call('setAmount', $rent->id, '1')->assertForbidden();
        $recurring()->call('askDelete', $rent->id)->assertForbidden();
        $this->assertSame(['2026-02', '2026-03', '2026-04', '2026-05'], $this->monthsWithRent());
    }

    private function tab(): Testable
    {
        return Livewire::test(CashFlowTab::class);
    }

    private function recurring(): RecurringExpense
    {
        return RecurringExpense::create(['name' => 'Affitto', 'amount' => '400.00', 'day_of_month' => 5])->refresh();
    }

    /** @return array<string, list<string>>  voci previste, per mese */
    private function forecastLabels(): array
    {
        $labels = [];

        foreach (app(CashForecaster::class)->forecast()->months as $month => $forecast) {
            foreach ($forecast->rows as $row) {
                $labels[$month][] = $row['entry']->label;
            }
        }

        return $labels;
    }

    /** @return list<string> */
    private function monthsWithRent(): array
    {
        return array_keys(array_filter($this->forecastLabels(), fn (array $labels) => in_array('Affitto', $labels, true)));
    }
}

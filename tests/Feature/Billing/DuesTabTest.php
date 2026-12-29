<?php

namespace Tests\Feature\Billing;

use App\Livewire\Billing\DuesTab;
use App\Models\BillingSetting;
use App\Models\Invoice;
use App\Services\Billing\InvoicePayments;
use App\Support\Authorization\PermissionCatalog as P;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Treasury\BuildsTreasury;

/** Oggi è il 28/12/2026 */
class DuesTabTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    private function tab(): Testable
    {
        return Livewire::actingAs($this->admin())->test(DuesTab::class);
    }

    public function test_the_list_is_filtered_as_the_client_does(): void
    {
        $this->invoice(['number' => 'TARDI']);
        $this->invoice(['number' => 'FUTURA', 'dues' => [$this->line(100000, '2027-06-01')]]);
        $this->invoice(['number' => 'FORNITORE', 'direction' => Invoice::RECEIVED]);
        app(InvoicePayments::class)->collect($this->invoice(['number' => 'PAGATA'])->dues->sole());

        $tab = $this->tab()->assertSee('27 giorni')->assertDontSee('FORNITORE')
            ->assertSeeInOrder(['Totale da incassare', "2.000,00\u{00A0}€", '2 fatture']);

        foreach (['a' => ['TARDI', 'FUTURA'], 's' => ['TARDI'], 'i' => ['PAGATA'], 't' => ['TARDI', 'FUTURA', 'PAGATA']] as $filter => $numbers) {
            $rows = $tab->set('filter', $filter)->viewData('rows');
            $this->assertSame($numbers, $rows->map(fn ($due) => $due->invoice->number)->values()->all(), $filter);
        }
    }

    public function test_an_invoice_is_collected_and_reopened_from_the_list(): void
    {
        $due = $this->invoice()->dues->sole();

        $tab = $this->tab()->call('setCollected', $due->id, true);
        $this->assertTrue($due->fresh()->isCollected());

        $tab->call('setCollected', $due->id, false);
        $this->assertSame(100000, $due->fresh()->residualCents());

        $tab->call('setExpectedOn', $due->id, '2027-02-10');
        $this->assertSame('2027-02-10', $due->fresh()->expected_on->toDateString());
        $tab->call('setExpectedOn', $due->id, '');
        $this->assertNull($due->fresh()->expected_on);
    }

    public function test_the_collected_flag_can_be_undone(): void
    {
        $due = $this->invoice(['number' => '7'])->dues->sole();

        $tab = $this->tab()->call('setCollected', $due->id, true)->assertSee('Fattura 7 segnata come incassata.');
        $tab->call('undoCollected')->assertSet('undo', null)->assertSet('notice', null);
        $this->assertFalse($due->fresh()->isCollected());

        $tab->call('setCollected', $due->id, true)->call('closeUndo')->assertDontSee('segnata come incassata')->call('undoCollected');
        $this->assertTrue($due->fresh()->isCollected());
    }

    /** Togliere la spunta cancella il legame con la banca: annullando deve tornare com'era */
    public function test_undoing_puts_back_the_bank_payment(): void
    {
        $due = $this->invoice(['number' => '7'])->dues->sole();
        $transaction = $this->transaction(99000, '2026-12-10');
        app(InvoicePayments::class)->collectFromBank($due, $transaction, $user = $this->admin());
        $payment = fn () => $due->payments()->sole()->only(['amount', 'paid_on', 'source', 'bank_transaction_id', 'user_id']);
        $before = $payment();

        $tab = $this->tab()->call('setCollected', $due->id, false)->assertSee('Fattura 7 di nuovo da incassare.');
        $this->assertFalse($due->fresh()->isCollected());
        $tab->call('undoCollected')->assertSet('notice', null);
        $this->assertEquals($before, $payment());
        $this->assertSame($user->id, $before['user_id']);
    }

    public function test_it_does_not_undo_when_something_changed_meanwhile(): void
    {
        $due = $this->invoice(['number' => '7'])->dues->sole();
        $other = $this->invoice(['number' => '8'])->dues->sole();
        $payments = app(InvoicePayments::class);
        $message = 'Non si può più annullare';

        // Un'altra persona l'ha già riaperta
        $tab = $this->tab()->call('setCollected', $due->id, true);
        $payments->reopen($due);
        $tab->call('undoCollected')->assertSee($message);

        // Il bonifico nel frattempo paga un'altra fattura
        $payments->collectFromBank($due, $transaction = $this->transaction(100000));
        $tab->call('setCollected', $due->id, false)->assertDontSee($message);
        $payments->collectFromBank($other, $transaction);
        $tab->call('undoCollected')->assertSee($message);
        $this->assertFalse($due->fresh()->isCollected());

        // Il movimento non c'è più
        $payments->reopen($other);
        $payments->collectFromBank($due, $transaction);
        $tab->call('setCollected', $due->id, false);
        $transaction->delete();
        $tab->call('undoCollected')->assertSee($message);
        $this->assertFalse($due->fresh()->isCollected());
    }

    /** Chi vede solo le fatture non deve ricevere dati della banca, nemmeno nello stato della pagina */
    public function test_the_undo_does_not_reveal_the_bank_payment(): void
    {
        $due = $this->invoice()->dues->sole();
        app(InvoicePayments::class)->collectFromBank($due, $this->transaction(100000, '2026-11-13'));

        $tab = Livewire::actingAs($this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT))->test(DuesTab::class)->call('setCollected', $due->id, false);
        $this->assertStringNotContainsString('bank_transaction_id', json_encode($tab->get('undo')));
        $this->assertStringNotContainsString('2026-11-13', json_encode($tab->get('undo')));
    }

    public function test_an_invoice_can_be_added_only_to_the_schedule(): void
    {
        $tab = $this->tab()->call('add')->assertSee('Fattura da incassare')
            ->set('form.client', 'Nuovo Cliente')->set('form.number', '9')->set('form.amount', '0')->call('save')->assertSet('formError', 'Importo non valido.')
            ->set('form.amount', '1.500,50')->set('form.issued_on', '2026-12-01')->set('form.term', '30')
            ->assertSee('Scade il 31/12/2026')
            ->call('save')->assertSet('form', null)->assertSee('Ho aggiunto Nuovo Cliente in rubrica.');

        $invoice = Invoice::sole();
        $this->assertSame([Invoice::SOURCE_SCHEDULE, 150050, null], [$invoice->source, $invoice->dues->sole()->netCents(), $invoice->taxable_amount]);
        Livewire::test(\App\Livewire\Billing\IssuedTab::class)->assertSee('Nessuna fattura emessa.');

        $tab->call('edit', $invoice->dues->sole()->id)->set('form.amount', '2000')->call('save')->assertSet('formError', null);
        $this->assertSame(200000, $invoice->fresh()->dues->sole()->netCents());

        $tab->call('askDelete', $invoice->fresh()->dues->sole()->id)->call('delete');
        $this->assertSame(0, Invoice::count());
    }

    public function test_only_the_term_of_a_registered_invoice_changes_here(): void
    {
        $due = $this->invoice(['source' => Invoice::SOURCE_XML])->dues->sole();
        $due->update(['expected_on' => '2027-01-15']);

        $this->tab()->call('edit', $due->id)->assertSet('changesTermOnly', true)
            ->set('form.amount', '1')->set('form.number', 'ALTRO')->set('form.issued_on', '2020-01-01')->set('form.term', 'x')->set('form.due_on', '2027-05-01')
            ->call('save')->assertSet('formError', null)
            ->call('askDelete', $due->id)->assertForbidden();

        $due = $due->fresh();
        $this->assertSame(['2027-05-01', null, 100000, '1', '2026-11-01'], [$due->due_on->toDateString(), $due->expected_on, $due->netCents(), $due->invoice->number, $due->invoice->issued_on->toDateString()]);
    }

    public function test_the_calendar_shows_every_month_and_opens_its_invoices(): void
    {
        $this->invoice(['number' => 'SCADUTA', 'totalCents' => 1000]);
        $this->invoice(['number' => 'DOMANI', 'totalCents' => 2000, 'dues' => [$this->line(2000, '2026-12-29')]]);
        $this->invoice(['number' => 'GENNAIO', 'dues' => [$this->line(100000, '2027-01-31')]]);

        // A dicembre si apre già l'anno che sta per cominciare
        $tab = $this->tab()->set('view', 'mesi')->assertSet('year', '2027')->assertSee('Totale in scadenza nel 2027')->assertDontSee('SCADUTA');
        $this->assertSame([100000, 0], array_slice($tab->viewData('calendar')['totals']->values()->all(), 0, 2));

        $tab->set('year', '2026')->call('showMonth', '2026-12')->assertSee('Fatture in scadenza a dicembre 2026')
            ->assertSee('SCADUTA')->assertSee('Scaduta da 27 giorni')->assertSee('DOMANI')->assertSee('Manca 1 giorno')->assertDontSee('GENNAIO')
            ->assertSee("30,00\u{00A0}€")->set('year', 'abc')->assertOk();
    }

    public function test_the_cost_of_the_delays_follows_the_rates(): void
    {
        $late = $this->invoice(['number' => 'TARDI', 'totalCents' => 1000000, 'dues' => [$this->line(1000000, '2026-11-01')]]);
        $manual = $this->invoice(['number' => 'A-MANO']);
        $this->invoice(['number' => 'FORNITORE', 'direction' => Invoice::RECEIVED]);
        app(InvoicePayments::class)->collectFromBank($late->dues->sole(), $this->transaction(1000000, '2026-11-11'));
        app(InvoicePayments::class)->collect($manual->dues->sole());

        $tab = $this->tab()->set('inflation', '2')->set('lateInterest', '10');
        $cost = $tab->viewData('lateCost');

        $this->assertSame([[], 1], [$cost->unpaid, count($cost->paidLate)]);
        // 10.000 € per 10 giorni: 5,48 € di inflazione, 27,40 € di mora più 40 € fissi
        $this->assertSame([10, 548, 6740], [$cost->paidLate[0]['days'], $cost->paidLate[0]['lost'], $cost->paidLate[0]['interest']]);
        $tab->assertSee('Non contate: 1 fatture segnate come incassate senza un bonifico collegato');
        $this->assertSame(['2.00', '10.00'], [BillingSetting::current()->inflation_rate, BillingSetting::current()->late_interest_rate]);

        // Un valore scritto a metà non si conserva
        $tab->set('inflation', 'x')->assertOk();
        $this->assertSame('2.00', BillingSetting::current()->inflation_rate);
    }

    public function test_readers_only_look(): void
    {
        $due = $this->invoice()->dues->sole();
        $tab = fn () => Livewire::actingAs($this->userWith(P::FATTURE_ACCESS))->test(DuesTab::class);

        $tab()->assertOk()->assertDontSee('Aggiungi fattura a mano')->assertDontSee('Modifica');
        $tab()->call('setCollected', $due->id, true)->assertForbidden();
        $tab()->call('setExpectedOn', $due->id, '2027-01-01')->assertForbidden();
        $tab()->call('add')->assertForbidden();
        $tab()->call('edit', $due->id)->assertForbidden();
        $tab()->set('inflation', '1')->assertForbidden();
        $this->assertFalse($due->fresh()->isCollected());
    }

    public function test_received_invoices_cannot_be_touched_from_here(): void
    {
        $due = $this->invoice(['direction' => Invoice::RECEIVED])->dues->sole();

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        $this->tab()->call('setCollected', $due->id, true);
    }
}

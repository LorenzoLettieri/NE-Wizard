<?php

namespace Tests\Feature\Billing;

use App\Livewire\InvoiceDuesSummary;
use App\Livewire\InvoiceDuesTable;
use App\Livewire\InvoicePaymentForm;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Livewire\Livewire;

class InvoiceDuesTest extends BillingTestCase
{
    use BuildsInvoices;

    public function test_access(): void
    {
        $this->invoice();
        $reader = $this->userWith(P::FATTURE_ACCESS);

        $this->actingAs($this->userWith())->get(route('fatture.scadenze'))->assertForbidden();
        $this->actingAs($reader)->get(route('fatture.scadenze'))->assertOk()->assertDontSee('manage-due');
        $this->actingAs($this->admin())->get(route('fatture.scadenze', ['direzione' => 'ricevute']))->assertOk()->assertSee('Totale da pagare');
        Livewire::actingAs($reader)->test(InvoicePaymentForm::class)->assertForbidden();
        Livewire::actingAs($this->userWith())->test(InvoiceDuesTable::class)->assertForbidden();
        Livewire::actingAs($this->userWith())->test(InvoiceDuesSummary::class)->assertForbidden();
    }

    public function test_three_installments_appear_in_three_months(): void
    {
        $this->invoice(['totalCents' => 30000, 'dues' => [
            $this->line(10000, '2027-01-15'), $this->line(10000, '2027-02-15'), $this->line(10000, '2027-03-15'),
        ]]);

        $calendar = Livewire::actingAs($this->admin())->test(InvoiceDuesSummary::class)->set('year', 2027)->viewData('calendar');

        $this->assertSame([10000, 10000, 10000, 0], array_column(array_slice($calendar['months'], 0, 4), 'cents'));
    }

    public function test_table_is_split_by_direction_and_filters(): void
    {
        $this->invoice(['number' => 'TARDI']);
        $this->invoice(['number' => 'FUTURA', 'dues' => [$this->line(100000, '2027-06-01')]]);
        $this->invoice(['number' => 'FORNITORE', 'direction' => Invoice::RECEIVED]);

        $table = Livewire::actingAs($this->admin())->test(InvoiceDuesTable::class)
            ->assertSee('TARDI')->assertSee('In ritardo di 27 giorni')->assertSee('FUTURA')->assertDontSee('FORNITORE');
        $table->call('setFilter', 'status', 'overdue')->assertSee('TARDI')->assertDontSee('FUTURA');
        $table->call('setFilter', 'status', 'settled')->assertDontSee('TARDI')->assertDontSee('FUTURA');
        Livewire::actingAs($this->admin())->test(InvoiceDuesTable::class, ['direction' => Invoice::RECEIVED])
            ->assertSee('FORNITORE')->assertDontSee('TARDI');
    }

    public function test_partial_payment_then_undo(): void
    {
        $due = $this->invoice()->dues->first();
        $form = Livewire::actingAs($this->admin())->test(InvoicePaymentForm::class)
            ->call('open', $due->id)
            ->assertSet('amount', '1000.00')->assertSet('paid_on', '2026-12-28')
            ->set('amount', '500')->call('savePayment')->assertHasNoErrors()
            ->assertDispatched('invoice-payments-changed')
            ->assertSet('amount', '500.00');

        $this->assertSame(50000, $due->fresh()->residualCents());
        Livewire::actingAs($this->admin())->test(InvoiceDuesTable::class)->assertSee('500,00 €');

        $form->set('amount', '500.01')->call('savePayment')->assertHasErrors('amount');
        $form->set('amount', '1')->set('paid_on', '2026-12-29')->call('savePayment')->assertHasErrors('paid_on');

        $form->call('removePayment', InvoicePayment::sole()->id);
        $this->assertSame(100000, $due->fresh()->residualCents());
    }

    public function test_payment_of_another_due_cannot_be_removed_from_here(): void
    {
        $due = $this->invoice()->dues->first();
        $payment = $this->invoice(['number' => '2'])->dues->first()->payments()->create(['amount' => 1]);

        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        Livewire::actingAs($this->admin())->test(InvoicePaymentForm::class)->call('open', $due->id)->call('removePayment', $payment->id);
    }

    public function test_expected_date_and_credit_note(): void
    {
        $due = $this->invoice()->dues->first();
        $note = $this->invoice(['documentType' => 'TD04', 'number' => 'NC1', 'totalCents' => 30000, 'issuedOn' => CarbonImmutable::parse('2026-12-10')]);

        Livewire::actingAs($this->admin())->test(InvoicePaymentForm::class)
            ->call('open', $due->id)->assertSee('NC1')
            ->set('expected_on', '2027-02-10')->call('saveExpectedDate')->assertHasNoErrors()
            ->set('credit_note_id', $note->id)->call('applyCreditNote')->assertHasNoErrors();

        $this->assertSame('2027-02-10', $due->fresh()->expected_on->toDateString());
        $this->assertSame(70000, $due->fresh()->residualCents());
    }

    public function test_a_month_opens_its_dues(): void
    {
        $this->invoice(['number' => 'SCADUTA', 'totalCents' => 1000, 'dues' => [$this->line(1000, '2026-12-01')]]);
        $this->invoice(['number' => 'DOMANI', 'totalCents' => 2000, 'dues' => [$this->line(2000, '2026-12-29')]]);
        $this->invoice(['number' => 'GENNAIO', 'dues' => [$this->line(100000, '2027-01-31')]]);

        Livewire::actingAs($this->userWith(P::FATTURE_ACCESS))->test(InvoiceDuesSummary::class)
            ->assertSee('Il mese più alto è dicembre')->assertDontSee('SCADUTA')
            ->call('showMonth', 12)->assertSee('Rate da incassare a dicembre 2026')->assertSee('SCADUTA')->assertSee('Scaduta da 27 giorni')
            ->assertSee('DOMANI')->assertSee('Scade domani')->assertDontSee('GENNAIO')->assertSee("30,00\u{00A0}€")
            ->set('year', 2027)->assertSet('month', null)->assertDontSee('SCADUTA');
    }
}

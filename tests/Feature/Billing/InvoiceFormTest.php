<?php

namespace Tests\Feature\Billing;

use App\Livewire\InvoiceForm;
use App\Models\Invoice;
use App\Services\Billing\InvoicePayments;
use Carbon\CarbonImmutable;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

class InvoiceFormTest extends BillingTestCase
{
    use BuildsInvoices;

    private function form(?Invoice $invoice = null): Testable
    {
        return Livewire::actingAs($this->admin())->test(InvoiceForm::class, $invoice === null ? [] : ['invoice' => $invoice]);
    }

    private function filled(array $values = []): Testable
    {
        $form = $this->form();

        foreach ($values + [
            'billing_contact_id' => $this->contact()->id,
            'number' => '135/A',
            'issued_on' => '2026-11-01',
            'taxable_amount' => '1000',
        ] as $property => $value) {
            $form->set($property, $value);
        }

        return $form;
    }

    public function test_totals_and_due_dates_follow_the_input(): void
    {
        $form = $this->filled()->assertSee('1.220,00 €');
        $this->assertSame([['id' => null, 'due_on' => '2026-12-01', 'expected_on' => null, 'amount' => '1220.00']], $form->get('dues'));

        $form->set('split_payment', true)->set('installments', 3);
        $this->assertSame(['333.33', '333.33', '333.34'], array_column($form->get('dues'), 'amount'));
        $this->assertSame(['2026-12-01', '2026-12-31', '2027-01-30'], array_column($form->get('dues'), 'due_on'));

        $form->call('save')->assertHasNoErrors()->assertRedirect(route('fatture.table'));

        $invoice = Invoice::sole();
        $this->assertSame('1220.00', $invoice->total_amount);
        $this->assertSame('1000.00', $invoice->payable_amount);
        $this->assertSame('135/A', $invoice->number);
        $this->assertCount(3, $invoice->dues);
    }

    public function test_refuses_invalid_data(): void
    {
        $this->filled(['taxable_amount' => '0', 'number' => '', 'issued_on' => '2026-12-29'])
            ->call('save')->assertHasErrors(['taxable_amount', 'number', 'issued_on']);

        $this->filled(['vat_code' => 'N6.3', 'split_payment' => true])->call('save')->assertHasErrors('split_payment');

        $this->filled()->set('terms', 'custom')->set('dues.0.due_on', '2026-10-31')->call('save')->assertHasErrors('dues.0.due_on');

        $this->filled()->set('terms', 'custom')->set('dues.0.amount', '10')->call('save')->assertHasErrors('form');

        $this->filled(['billing_contact_id' => 999])->call('save')->assertHasErrors('billing_contact_id');

        $this->assertSame(0, Invoice::count());
    }

    public function test_invalid_text_does_not_break_the_totals(): void
    {
        $this->filled(['taxable_amount' => 'abc'])->assertOk()->call('save')->assertHasErrors('taxable_amount');
    }

    public function test_duplicate_is_reported_on_the_number(): void
    {
        $this->invoice(['number' => '135/a']);

        $this->filled()->call('save')->assertHasErrors('number')->assertSee('già registrata');
    }

    public function test_credit_note_needs_an_invoice_and_reduces_it(): void
    {
        $invoice = $this->invoice();
        $form = $this->filled(['document_type' => 'TD04', 'number' => 'NC1', 'taxable_amount' => '100', 'vat_code' => 'N6.3']);

        $form->call('save')->assertHasErrors('credited_invoice_number');
        $form->set('credited_invoice_id', $invoice->id)->call('save')->assertHasNoErrors();

        $this->assertSame(90000, $invoice->fresh()->balance()->residualCents());
    }

    public function test_withholding_reduces_the_amount_to_pay(): void
    {
        $this->filled(['direction' => 'ricevuta', 'document_type' => 'TD06', 'withholding_amount' => '200'])
            ->call('save')->assertHasNoErrors();

        $this->assertSame('1020.00', Invoice::sole()->payable_amount);
    }

    public function test_edit_keeps_payments(): void
    {
        $invoice = $this->invoice();
        app(InvoicePayments::class)->record($invoice->dues->first(), 40000, CarbonImmutable::parse('2026-12-10'));

        $this->form($invoice)
            ->assertSet('taxable_amount', '1000.00')
            ->set('terms', '60')
            ->set('description', 'Lavori di novembre')
            ->call('save')->assertHasNoErrors();

        $invoice = $invoice->fresh();
        $this->assertSame('Lavori di novembre', $invoice->description);
        $this->assertSame('2026-12-31', $invoice->dues->sole()->due_on->toDateString());
        $this->assertSame(60000, $invoice->balance()->residualCents());
    }

    /** Caso che il pacchetto sbaglia: ogni salvataggio riscriveva tutti i dati e il secondo utente veniva respinto */
    public function test_two_users_editing_different_invoices_do_not_block_each_other(): void
    {
        $first = $this->invoice(['number' => '1']);
        $second = $this->invoice(['number' => '2']);
        $firstForm = $this->form($first);
        $secondForm = $this->form($second);

        $firstForm->set('description', 'Modifica del primo utente')->call('save')->assertHasNoErrors();
        $secondForm->set('description', 'Modifica del secondo utente')->call('save')->assertHasNoErrors();

        $this->assertSame(['Modifica del primo utente', 'Modifica del secondo utente'], [$first->fresh()->description, $second->fresh()->description]);
    }

    public function test_xml_invoice_ignores_amounts_sent_by_the_browser(): void
    {
        $invoice = $this->invoice(['source' => Invoice::SOURCE_XML]);

        $this->form($invoice)
            ->set('taxable_amount', '1')->set('number', 'ALTRO')->set('billing_contact_id', 999)
            ->set('dues.0.due_on', '2027-05-01')
            ->call('save')->assertHasNoErrors();

        $invoice = $invoice->fresh();
        $this->assertSame('1000.00', $invoice->total_amount);
        $this->assertSame('1', $invoice->number);
        $this->assertSame('2027-05-01', $invoice->dues->sole()->due_on->toDateString());
    }

    public function test_new_contact_is_selected(): void
    {
        $contact = $this->contact('Nuovo Srl');

        $this->form()->dispatch('billing-contact-saved', id: $contact->id)->assertSet('billing_contact_id', $contact->id);
    }
}

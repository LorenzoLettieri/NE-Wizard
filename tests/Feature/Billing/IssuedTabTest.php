<?php

namespace Tests\Feature\Billing;

use App\Livewire\Billing\IssuedTab;
use App\Models\BillingContact;
use App\Models\Invoice;
use App\Models\Media;
use App\Services\Billing\InvoicePayments;
use App\Support\Authorization\PermissionCatalog as P;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Treasury\BuildsTreasury;

class IssuedTabTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    private function tab(): Testable
    {
        return Livewire::actingAs($this->admin())->test(IssuedTab::class);
    }

    private function filled(array $values = []): Testable
    {
        $tab = $this->tab()->call('add');

        foreach ($values + ['number' => '135/A', 'issued_on' => '2026-11-01', 'client' => 'Cliente Prova Srl', 'taxable' => '1.000,00'] as $field => $value) {
            $tab->set("form.{$field}", $value);
        }

        return $tab;
    }

    public function test_an_invoice_is_registered_with_the_fields_of_the_client(): void
    {
        $this->filled()
            ->assertSee('Fattura già emessa sul gestionale')
            ->assertSee("Totale 1.220,00\u{00A0}€, IVA 220,00\u{00A0}€. Scade il 31/12/2026, mancano 3 giorni.")
            ->call('save')->assertSet('formError', null)->assertSet('form', null)
            ->assertSee('Fattura 135/A salvata. Ho aggiunto Cliente Prova Srl in rubrica.')
            ->assertSee('Dal gestionale')->assertSee('Mancano 3 giorni');

        $invoice = Invoice::sole();
        $this->assertSame(['1220.00', '220.00', '2026-12-31'], [$invoice->total_amount, $invoice->vat_amount, $invoice->dues->sole()->due_on->toDateString()]);
        $this->assertSame('cliente', BillingContact::sole()->role);
    }

    public function test_split_payment_leaves_the_vat_to_the_client(): void
    {
        $this->filled(['split_payment' => true, 'is_collected' => true])
            ->assertSee("Da incassare 1.000,00\u{00A0}€")
            ->call('save')->assertSet('formError', null)->assertSee('Incassata');

        $this->assertSame(['1220.00', '1000.00', true], [Invoice::sole()->total_amount, Invoice::sole()->payable_amount, Invoice::sole()->dues->sole()->isCollected()]);
    }

    public static function mistakes(): array
    {
        return [
            'numero' => [['number' => ' '], 'Scrivi numero e cliente.'],
            'cliente' => [['client' => ''], 'Scrivi numero e cliente.'],
            'importo zero' => [['taxable' => '0'], "L'imponibile non è valido."],
            'importo scritto male' => [['taxable' => 'abc'], "L'imponibile non è valido."],
            'futura' => [['issued_on' => '2026-12-29'], 'La data non può essere futura.'],
            'data inesistente' => [['issued_on' => '2026-02-31'], 'La data non è valida.'],
            'scadenza mancante' => [['term' => 'x'], 'Scrivi la data di scadenza.'],
            'scadenza prima' => [['term' => 'x', 'due_on' => '2026-10-31'], 'La scadenza è prima della data della fattura.'],
            'nota senza fattura' => [['type' => 'TD04'], 'Scrivi il numero della fattura collegata.'],
            'split senza IVA' => [['vat_code' => 'N6.3', 'split_payment' => true], 'Lo split payment non si usa con IVA a 0%.'],
            'IVA inventata' => [['vat_code' => '99'], "Scegli l'IVA dall'elenco."],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('mistakes')]
    public function test_mistakes_are_explained(array $values, string $message): void
    {
        $this->filled($values)->call('save')->assertSet('formError', $message);
        $this->assertSame([0, 0], [Invoice::count(), BillingContact::count()]);
    }

    public function test_the_same_number_in_the_year_is_refused(): void
    {
        $this->invoice(['number' => '135/a']);

        $this->filled()->call('save')->assertSet('formError', 'Questa fattura è già presente: stesso numero e stesso anno.');
    }

    public function test_a_credit_note_reduces_its_invoice(): void
    {
        $invoice = $this->invoice();

        $this->filled(['type' => 'TD04', 'number' => 'NC1', 'taxable' => '100', 'vat_code' => 'N6.3', 'credited_number' => '1'])
            ->call('save')->assertSet('formError', null)->assertSee('(nota di credito)')->assertSee("-100,00\u{00A0}€");

        $this->assertSame(90000, $this->residual($invoice->fresh()));
    }

    public function test_a_payment_already_in_the_bank_is_found(): void
    {
        $this->transaction(122000, '2026-12-10', 'Da CLIENTE PROVA SRL saldo fatt. 135/A');

        $this->filled()->call('save')->assertSee("L'ho trovata pagata nei movimenti della banca e segnata come incassata.");

        $this->assertSame('2026-12-10', Invoice::sole()->dues->sole()->collectedOn()->toDateString());
    }

    public function test_editing_keeps_the_bank_payment_on_the_new_amount(): void
    {
        $invoice = $this->invoice(['number' => '7']);
        $transaction = $this->transaction(100000);
        app(InvoicePayments::class)->collectFromBank($invoice->dues->sole(), $transaction);

        $this->tab()->call('edit', $invoice->id)
            ->assertSee('Modifica fattura 7')->assertSet('form.taxable', '1000,00')->assertSet('form.is_collected', true)
            ->set('form.taxable', '2000')->set('form.description', 'Lavori di novembre')->call('save')->assertSet('formError', null);

        $due = $invoice->fresh()->dues->sole();
        $this->assertSame([200000, true, $transaction->id], [$due->netCents(), $due->isCollected(), $due->payments->sole()->bank_transaction_id]);
        $this->assertSame('Lavori di novembre', $invoice->fresh()->description);
    }

    /** Caso che il pacchetto sbaglia: ogni salvataggio riscriveva tutti i dati e il secondo utente veniva respinto */
    public function test_two_users_editing_different_invoices_do_not_block_each_other(): void
    {
        $first = $this->invoice(['number' => '1']);
        $second = $this->invoice(['number' => '2']);
        $firstTab = $this->tab()->call('edit', $first->id);
        $secondTab = $this->tab()->call('edit', $second->id);

        $firstTab->set('form.description', 'Primo')->call('save')->assertSet('formError', null);
        $secondTab->set('form.description', 'Secondo')->call('save')->assertSet('formError', null);

        $this->assertSame(['Primo', 'Secondo'], [$first->fresh()->description, $second->fresh()->description]);
    }

    public function test_the_pdf_is_stored_replaced_and_deleted(): void
    {
        Storage::fake(Media::PRIVATE_DISK);
        $pdf = fn () => UploadedFile::fake()->createWithContent('scansione.pdf', "%PDF-1.4\ncontenuto");

        $this->filled()->set('pdf', $pdf())->call('save')->assertSet('formError', null)->assertSee(route('media.download', Media::sole()));
        $invoice = Invoice::sole();
        $first = $invoice->media->sole();
        $this->assertSame('Fattura 2026-11-01 Cliente Prova Srl 135-A.pdf', $first->file_name);

        $this->tab()->call('edit', $invoice->id)->set('pdf', $pdf())->call('save')->assertSet('formError', null);
        $second = $invoice->fresh()->media->sole();
        Storage::disk(Media::PRIVATE_DISK)->assertMissing($first->file_path);
        Storage::disk(Media::PRIVATE_DISK)->assertExists($second->file_path);

        $this->tab()->call('edit', $invoice->id)->set('pdf', UploadedFile::fake()->create('foto.png', 10, 'image/png'))->call('save')
            ->assertSet('formError', 'Il file allegato deve essere un PDF fino a 10 MB.');

        $this->tab()->call('askDelete', $invoice->id)->assertSee('Eliminare la fattura 135/A?')->call('delete')->assertSee('Nessuna fattura emessa.');
        $this->assertSame([0, 0], [Invoice::count(), Media::count()]);
        Storage::disk(Media::PRIVATE_DISK)->assertMissing($second->file_path);
    }

    public function test_imported_invoices_cannot_be_changed(): void
    {
        $invoice = $this->invoice(['source' => Invoice::SOURCE_XML]);

        $this->tab()->assertSee('Importata')->assertDontSee('Modifica')->call('edit', $invoice->id)->assertForbidden();
        $this->tab()->call('askDelete', $invoice->id)->assertForbidden();
        $this->assertSame('1', $invoice->fresh()->number);
    }

    public function test_actions_follow_the_permissions(): void
    {
        $invoice = $this->invoice();
        $reader = $this->userWith(P::FATTURE_ACCESS);
        $editor = $this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT);

        Livewire::actingAs($this->userWith())->test(IssuedTab::class)->assertForbidden();
        Livewire::actingAs($reader)->test(IssuedTab::class)->assertOk()->assertDontSee('Inserisci fattura')->assertDontSee('Modifica')->call('add')->assertForbidden();
        Livewire::actingAs($reader)->test(IssuedTab::class)->call('edit', $invoice->id)->assertForbidden();
        Livewire::actingAs($editor)->test(IssuedTab::class)->assertSee('Modifica')->assertDontSee('Elimina')->call('askDelete', $invoice->id)->assertForbidden();

        // Il permesso si ricontrolla a ogni azione
        $tab = Livewire::actingAs($editor)->test(IssuedTab::class)->call('add');
        $editor->revokePermissionTo(P::FATTURE_EDIT);
        $tab->call('save')->assertForbidden();
    }

    /** La stessa fattura scritta prima in "Scadenze fatture" non si conta due volte */
    public function test_a_registered_invoice_replaces_the_one_added_to_the_schedule(): void
    {
        $scheduled = $this->invoice(['number' => '135/A', 'source' => Invoice::SOURCE_SCHEDULE, 'issuedOn' => CarbonImmutable::parse('2026-11-01')]);
        app(InvoicePayments::class)->collect($scheduled->dues->sole());

        $this->filled()->call('save')->assertSet('formError', null);

        $this->assertSame([Invoice::SOURCE_MANUAL, true], [Invoice::sole()->source, Invoice::sole()->dues->sole()->isCollected()]);
    }
}

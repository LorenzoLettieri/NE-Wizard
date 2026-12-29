<?php

namespace Tests\Feature\Billing;

use App\Livewire\Billing\ImportTab;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\Invoice;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoiceImport;
use App\Services\Billing\InvoiceImportResult;
use App\Support\Authorization\PermissionCatalog as P;
use App\Support\Billing\BillingTab;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Support\FatturaPaXml;

class InvoiceImportTest extends BillingTestCase
{
    use BuildsInvoices;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        BillingSetting::current()->update(['company_name' => 'Nostra Srl', 'vat_number' => FatturaPaXml::OUR_VAT]);
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->files, is_file(...)));
        parent::tearDown();
    }

    private function import(string ...$documents): InvoiceImportResult
    {
        return app(InvoiceImport::class)->import(array_map(function (string $xml, int $index): array {
            $path = $this->files[] = (string) tempnam(sys_get_temp_dir(), 'test');
            file_put_contents($path, $xml);

            return ['path' => $path, 'name' => "f{$index}.xml"];
        }, $documents, array_keys($documents)));
    }

    public function test_imports_issued_received_and_credit_note_in_any_order(): void
    {
        $result = $this->import(
            FatturaPaXml::issued(['type' => 'TD04', 'number' => '2/A', 'date' => '2026-11-20', 'taxable' => '100.00', 'vat' => '22.00', 'credited' => [['1/A', '2026-11-01']]]),
            FatturaPaXml::issued(),
            FatturaPaXml::received(['type' => 'TD06', 'withholding' => '200.00', 'dues' => [['2026-12-01', '1020.00']]]),
        );

        $this->assertSame([1, 2, 2], [$result->received, $result->issued, $result->newContacts]);
        $issued = Invoice::where('number', '1/A')->where('direction', Invoice::ISSUED)->sole();
        $this->assertSame(109800, $this->residual($issued));
        $this->assertSame(Invoice::SOURCE_XML, $issued->source);
        $this->assertSame('cliente', $issued->contact->role);

        $received = Invoice::where('direction', Invoice::RECEIVED)->sole();
        $this->assertSame('1020.00', $received->payable_amount);
        $this->assertSame('fornitore', $received->contact->role);
    }

    public function test_importing_twice_creates_nothing(): void
    {
        $documents = [FatturaPaXml::issued(), FatturaPaXml::received(), FatturaPaXml::received()];
        $this->assertSame(1, $this->import(...$documents)->duplicates);
        $again = $this->import(...$documents);

        $this->assertSame([0, 0, 3, 0], [$again->received, $again->issued, $again->duplicates, $again->newContacts]);
        $this->assertSame([2, 2], [Invoice::count(), BillingContact::count()]);
    }

    public function test_an_invoice_written_by_hand_is_recognised(): void
    {
        $contact = $this->contact('Cliente Srl', ['vat_number' => FatturaPaXml::CLIENT_VAT]);
        $this->invoice(['contactId' => $contact->id, 'number' => '1 / a']);

        $this->assertSame(1, $this->import(FatturaPaXml::issued())->duplicates);
        $this->assertSame('1000.00', Invoice::sole()->total_amount);
    }

    public function test_contact_is_matched_by_vat_then_name_and_completed(): void
    {
        $byVat = $this->contact('Nome vecchio', ['vat_number' => FatturaPaXml::CLIENT_VAT]);
        $byName = $this->contact('fornitore srl', ['role' => 'fornitore', 'city' => 'Roma']);

        $this->assertSame(0, $this->import(FatturaPaXml::issued(), FatturaPaXml::received())->newContacts);
        $this->assertTrue(Invoice::where('direction', Invoice::ISSUED)->sole()->contact->is($byVat));
        $this->assertTrue(Invoice::where('direction', Invoice::RECEIVED)->sole()->contact->is($byName));
        $this->assertSame(['Nome vecchio', 'Milano'], [$byVat->refresh()->name, $byVat->city]);
        $this->assertSame([FatturaPaXml::SUPPLIER_VAT, 'Roma'], [$byName->refresh()->vat_number, $byName->city]);
    }

    public function test_a_known_contact_accepts_an_invoice_without_the_address(): void
    {
        $contact = $this->contact('Cliente Srl', ['vat_number' => FatturaPaXml::CLIENT_VAT, 'city' => 'Roma']);

        $this->import((string) preg_replace('/<Sede>.*?<\/Sede>/s', '', FatturaPaXml::issued()));
        $this->assertSame(['Roma', null], [$contact->refresh()->city, $contact->address]);
        $this->assertTrue(Invoice::sole()->contact->is($contact));
    }

    public function test_an_issued_invoice_with_instalments_keeps_the_last_due(): void
    {
        $result = $this->import(FatturaPaXml::issued(['dues' => [['2026-12-01', '610.00'], ['2027-01-31', '610.00']]]));

        $this->assertSame(1, $result->installments);
        $due = Invoice::sole()->dues->sole();
        $this->assertSame(['2027-01-31', 122000], [$due->due_on->toDateString(), $due->netCents()]);
        $this->assertStringContainsString('Uso l\'ultima scadenza per tutto l\'importo.', $result->message());
    }

    public function test_excluded_documents_have_a_reason(): void
    {
        $result = $this->import(
            FatturaPaXml::issued(['type' => 'TD17']),
            FatturaPaXml::file(['name' => 'X', 'vat' => FatturaPaXml::SUPPLIER_VAT], ['name' => 'Y', 'vat' => FatturaPaXml::CLIENT_VAT], [[]]),
            '<rotto',
            FatturaPaXml::issued(['date' => '2027-01-01']),
            '<FileMetadati/>',
        );

        $this->assertCount(3, $result->unread);
        $this->assertSame(1, $result->others);
        $this->assertFalse($result->isComplete());
        $this->assertStringContainsString('autofattura', $result->message());
        $this->assertStringContainsString('futuro', $result->message());
        $this->assertStringContainsString('Saltate perché non riguardano la tua partita IVA: 1.', $result->message());
        $this->assertSame([0, 0], [Invoice::count(), BillingContact::count()]);
    }

    /** Al primo uso il cliente non deve compilare nulla: la sua azienda è quella presente in tutte le fatture */
    public function test_company_is_recognised_from_the_invoices(): void
    {
        BillingSetting::current()->update(['company_name' => null, 'vat_number' => null]);

        $result = $this->import(FatturaPaXml::received(), FatturaPaXml::issued());

        $this->assertSame('Nostra Srl', $result->company);
        $this->assertSame([FatturaPaXml::OUR_VAT, 'Milano'], [BillingSetting::current()->vat_number, BillingSetting::current()->city]);
        $this->assertSame([1, 1], [$result->received, $result->issued]);
    }

    public function test_company_is_asked_when_it_cannot_be_recognised(): void
    {
        BillingSetting::current()->update(['company_name' => null, 'vat_number' => null]);

        try {
            $this->import(FatturaPaXml::received());
            $this->fail('Una sola fattura non dice chi siamo.');
        } catch (BillingException $exception) {
            $this->assertStringContainsString('Dati azienda', $exception->getMessage());
        }

        $this->assertSame(0, Invoice::count());
        $this->assertNull(BillingSetting::current()->vat_number);
    }

    public function test_the_page_imports_and_opens_the_right_tab(): void
    {
        $this->upload(FatturaPaXml::issued())->assertRedirect(route('fatturazione.tab', BillingTab::Issued));
        $this->upload(FatturaPaXml::issued(), FatturaPaXml::received())->assertRedirect(route('fatturazione.tab', BillingTab::Received));
        $this->assertStringContainsString('Ricevute importate: 1. Emesse importate: 0. Già presenti: 1.', session('billing.notice')[0]);
        $this->upload(FatturaPaXml::issued())->assertNoRedirect()->assertSee('Già presenti: 1.');
    }

    public function test_the_page_refuses_other_files_and_other_users(): void
    {
        Livewire::actingAs($this->admin())->test(ImportTab::class)
            ->set('invoiceFiles', [UploadedFile::fake()->create('f.pdf', 10)])->call('importInvoices')
            ->assertSee('Servono lo ZIP o gli XML');

        $editor = $this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT);
        $this->actingAs($editor)->get(route('fatturazione.tab', BillingTab::Import))->assertForbidden();
        Livewire::actingAs($editor)->test(ImportTab::class)->assertForbidden();

        $treasurer = $this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS, P::TESORERIA_EDIT);
        Livewire::actingAs($treasurer)->test(ImportTab::class)->assertOk()->call('importInvoices')->assertForbidden();
    }

    private function upload(string ...$documents)
    {
        return Livewire::actingAs($this->admin())->test(ImportTab::class)
            ->set('invoiceFiles', array_map(fn (string $xml, int $index) => UploadedFile::fake()->createWithContent("f{$index}.xml", $xml), $documents, array_keys($documents)))
            ->call('importInvoices');
    }
}

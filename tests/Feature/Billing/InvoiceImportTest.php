<?php

namespace Tests\Feature\Billing;

use App\Livewire\InvoiceImportForm;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\Invoice;
use App\Services\Billing\InvoiceImport;
use App\Support\Authorization\PermissionCatalog as P;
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

    /** @return list<array{path: string, name: string}> */
    private function uploads(string ...$documents): array
    {
        return array_map(function (string $xml, int $index): array {
            $path = $this->files[] = (string) tempnam(sys_get_temp_dir(), 'test');
            file_put_contents($path, $xml);

            return ['path' => $path, 'name' => "f{$index}.xml"];
        }, $documents, array_keys($documents));
    }

    private function import(string ...$documents): array
    {
        $service = app(InvoiceImport::class);
        $plan = $service->analyze($this->uploads(...$documents));
        $service->apply($plan);

        return $plan;
    }

    public function test_analyze_does_not_write(): void
    {
        $plan = app(InvoiceImport::class)->analyze($this->uploads(FatturaPaXml::issued(), FatturaPaXml::received()));

        $this->assertNull($plan['fatal']);
        $this->assertCount(2, $plan['invoices']);
        $this->assertCount(2, $plan['contacts']);
        $this->assertSame([0, 0], [Invoice::count(), BillingContact::count()]);
    }

    public function test_imports_issued_received_and_credit_note_in_any_order(): void
    {
        $this->import(
            FatturaPaXml::issued(['type' => 'TD04', 'number' => '2/A', 'date' => '2026-11-20', 'taxable' => '100.00', 'vat' => '22.00', 'credited' => [['1/A', '2026-11-01']]]),
            FatturaPaXml::issued(),
            FatturaPaXml::received(['type' => 'TD06', 'withholding' => '200.00', 'dues' => [['2026-12-01', '1020.00']]]),
        );

        $issued = Invoice::where('number', '1/A')->where('direction', Invoice::ISSUED)->sole();
        $this->assertSame(109800, $issued->balance()->residualCents());
        $this->assertSame(Invoice::SOURCE_XML, $issued->source);
        $this->assertSame('cliente', $issued->contact->role);

        $received = Invoice::where('direction', Invoice::RECEIVED)->sole();
        $this->assertSame('1020.00', $received->payable_amount);
        $this->assertSame('fornitore', $received->contact->role);
        $this->assertSame(2, BillingContact::count());
    }

    public function test_importing_twice_creates_nothing(): void
    {
        $documents = [FatturaPaXml::issued(), FatturaPaXml::received(), FatturaPaXml::received()];
        $this->import(...$documents);
        $plan = $this->import(...$documents);

        $this->assertSame([[], []], [$plan['invoices'], $plan['contacts']]);
        $this->assertCount(2, $plan['existing']);
        $this->assertSame([2, 2], [Invoice::count(), BillingContact::count()]);
    }

    public function test_manual_invoice_is_recognised_and_a_different_amount_is_shown(): void
    {
        $contact = $this->contact('Cliente Srl', ['vat_number' => FatturaPaXml::CLIENT_VAT]);
        $this->invoice(['contactId' => $contact->id, 'number' => '1 / a', 'totalCents' => 100000]);

        $plan = $this->import(FatturaPaXml::issued());

        $this->assertSame([100000, 122000], $plan['existing'][0]['difference']);
        $this->assertSame(1, Invoice::count());
    }

    public function test_contact_is_matched_by_vat_then_name(): void
    {
        $byVat = $this->contact('Nome vecchio', ['vat_number' => FatturaPaXml::CLIENT_VAT]);
        $byName = $this->contact('fornitore srl', ['role' => 'fornitore']);

        $plan = $this->import(FatturaPaXml::issued(), FatturaPaXml::received());

        $this->assertSame([], $plan['contacts']);
        $this->assertTrue(Invoice::where('direction', 'emessa')->sole()->contact->is($byVat));
        $this->assertTrue(Invoice::where('direction', 'ricevuta')->sole()->contact->is($byName));
    }

    public function test_a_new_supplier_with_two_invoices_is_created_once(): void
    {
        $this->import(FatturaPaXml::received(['number' => '1']), FatturaPaXml::received(['number' => '2']));

        $this->assertSame(1, BillingContact::count());
        $this->assertSame(2, BillingContact::sole()->invoices()->count());
    }

    public function test_excluded_documents_have_a_reason(): void
    {
        $plan = app(InvoiceImport::class)->analyze($this->uploads(
            FatturaPaXml::issued(['type' => 'TD17']),
            FatturaPaXml::file(['name' => 'X', 'vat' => FatturaPaXml::SUPPLIER_VAT], ['name' => 'Y', 'vat' => FatturaPaXml::CLIENT_VAT], [[]]),
            '<rotto',
            FatturaPaXml::issued(['date' => '2027-01-01']),
            '<FileMetadati/>',
        ));

        $reasons = implode(' | ', array_column($plan['skipped'], 'reason'));
        $this->assertCount(4, $plan['skipped']);
        $this->assertStringContainsString('TD17', $reasons);
        $this->assertStringContainsString('nostra azienda', $reasons);
        $this->assertStringContainsString('illeggibile', $reasons);
        $this->assertStringContainsString('futuro', $reasons);
        $this->assertSame(1, $plan['ignored']);
        $this->assertSame([], $plan['contacts']);
    }

    public function test_failure_leaves_no_partial_records(): void
    {
        $service = app(InvoiceImport::class);
        $plan = $service->analyze($this->uploads(FatturaPaXml::issued(['number' => '1']), FatturaPaXml::issued(['number' => '2'])));
        $plan['invoices'][1]['data']['payableCents'] = 1;

        try {
            $service->apply($plan);
            $this->fail('La scrittura doveva fallire.');
        } catch (\RuntimeException) {
            $this->assertSame([0, 0], [Invoice::count(), BillingContact::count()]);
        }
    }

    public function test_company_data_is_required(): void
    {
        BillingSetting::current()->update(['vat_number' => null]);

        $this->assertNotNull(app(InvoiceImport::class)->analyze([])['fatal']);
        $this->actingAs($this->admin())->get(route('fatture.import'))->assertOk()->assertSee(route('fatture.impostazioni'));
    }

    public function test_page_permissions(): void
    {
        $editor = $this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT);

        $this->actingAs($editor)->get(route('fatture.import'))->assertForbidden();
        Livewire::actingAs($editor)->test(InvoiceImportForm::class)->assertForbidden();
        $this->actingAs($this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT, P::FATTURE_IMPORT))->get(route('fatture.import'))->assertOk();
    }

    public function test_component_previews_then_saves(): void
    {
        $form = Livewire::actingAs($this->admin())->test(InvoiceImportForm::class)
            ->set('files', [UploadedFile::fake()->createWithContent('f.xml', FatturaPaXml::issued()), UploadedFile::fake()->createWithContent('g.xml', FatturaPaXml::received(['dues' => []]))])
            ->assertHasNoErrors()
            ->call('analyze')
            ->assertSee('Cliente Srl')->assertSee('Senza data di scadenza')->assertSee('Importa 2 documenti');
        $this->assertSame(0, Invoice::count());

        $form->call('apply')->assertSee('2 documenti importati e 2 nuovi contatti in rubrica.');
        $this->assertSame(2, Invoice::count());
    }

    public function test_component_asks_again_when_data_changed(): void
    {
        $form = Livewire::actingAs($this->admin())->test(InvoiceImportForm::class)
            ->set('files', [UploadedFile::fake()->createWithContent('f.xml', FatturaPaXml::issued())])
            ->call('analyze');

        $this->contact('Cliente Srl', ['vat_number' => FatturaPaXml::CLIENT_VAT]);

        $form->call('apply')->assertSee('I dati sono cambiati');
        $this->assertSame(0, Invoice::count());
    }

    public function test_component_refuses_other_files(): void
    {
        Livewire::actingAs($this->admin())->test(InvoiceImportForm::class)
            ->set('files', [UploadedFile::fake()->create('f.pdf', 10)])->assertHasErrors('files.0');
    }
}

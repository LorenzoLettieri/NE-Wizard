<?php

namespace Tests\Feature\Treasury;

use App\Livewire\BankStatementImportForm;
use App\Livewire\BankTransferReceiptsForm;
use App\Models\BankStatement;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\Media;
use App\Support\Authorization\PermissionCatalog as P;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\BuildsInvoices;
use Tests\Support\PdfPages;

/**
 * PDF della banca: il browser ne estrae il testo, quindi qui si parte dalle parole già estratte.
 */
class PdfImportTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
        Storage::fake(Media::PRIVATE_DISK);
    }

    public function test_a_credem_pdf_is_checked_and_imported_with_its_contacts(): void
    {
        $this->account();
        BillingSetting::current()->update(['company_name' => 'Azienda Prova Srl']);
        $this->contact('Cliente Noto S.r.l.');

        $form = $this->analyze((new PdfPages)
            ->credemStatement('30 settembre 2026', '1.000,00', '3.000,00', [['05/09/2026', ['BONIFICO A CREDITO', 'CLIENTE NOTO SRL ROMA', 'FATT 12/A'], '2.000,00', true]])
            ->credemStatement('31 ottobre 2026', '3.000,00', '2.480,00', [
                ['10/10/2026', ['DISPOSIZIONI TELEMATICHE', 'FORNITORE ESEMPIO SPA', 'FATTURA 7'], '500,00', false],
                ['27/10/2026', ['COMMISSIONI'], '20,00', false],
            ]))
            ->assertSee('I conti tornano in tutti e 2 gli estratti conto')
            ->assertSee('Fornitore Esempio S.p.A.')
            ->assertDontSee('Colonne sbagliate?')
            ->assertSet('preview.newContacts', ['Fornitore Esempio S.p.A.']);
        $this->assertSame(0, BankTransaction::count());

        $form->call('apply')->assertSee('3 movimenti importati')->assertSee('Contatti aggiunti in rubrica: 1');
        $this->assertSame(['1000.00', '2480.00', '2026-10-31'], [BankStatement::sole()->opening_balance, BankStatement::sole()->closing_balance, BankStatement::sole()->closing_on->toDateString()]);
        $this->assertSame('fornitore', BillingContact::where('name', 'Fornitore Esempio S.p.A.')->sole()->role);
        $this->assertSame(2, BillingContact::count());
    }

    public function test_the_statement_warns_about_missing_and_wrong_statements(): void
    {
        $this->account();

        $this->analyze((new PdfPages)
            ->credemStatement('31 marzo 2026', '1.000,00', '900,00', [['10/03/2026', ['F24'], '100,00', false]])
            ->credemStatement('30 settembre 2026', '500,00', '450,00', [['10/09/2026', ['F24'], '60,00', false]]))
            ->assertSee('nell\'estratto conto al 30/09/2026')
            ->assertSee('Manca qualche estratto conto prima di quello al 30/09/2026');
    }

    public function test_rows_can_be_skipped_or_flipped_before_importing(): void
    {
        $this->account();
        $form = $this->analyze((new PdfPages)->page()
            ->row(800, [40 => 'Data', 200 => 'Descrizione', 480 => 'Importo'])
            ->row(780, [40 => '05/11/2026', 200 => 'Storno', 480 => '30,00'])
            ->row(760, [40 => '06/11/2026', 200 => 'Spesa', 480 => '-20,00'])
            ->row(740, [40 => '07/11/2026', 200 => 'Da saltare', 480 => '-10,00']));

        $form->set('skipped', ['2'])->call('flip', 0)->assertSet('skipped', ['2'])->call('apply')->assertSee('2 movimenti importati');
        $this->assertSame(['-30.00', '-20.00'], BankTransaction::orderBy('id')->pluck('amount')->all());
    }

    public function test_contacts_are_not_added_without_the_permission_or_the_choice(): void
    {
        $this->account();
        $pages = fn () => (new PdfPages)->credemStatement('31 ottobre 2026', '100,00', '80,00', [['10/10/2026', ['DISPOSIZIONI TELEMATICHE', 'FORNITORE ESEMPIO'], '20,00', false]]);

        $this->analyze($pages())->set('add_contacts', false)->call('apply')->assertSee('1 movimento importato');
        $this->assertSame(0, BillingContact::count());

        BankStatement::query()->delete();
        $this->actingAs($this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS, P::TESORERIA_EDIT));
        $this->analyze($pages())->assertDontSee('Aggiungi in rubrica')->set('add_contacts', true)->call('apply')->assertSee('1 movimento importato');
        $this->assertSame(0, BillingContact::count());
    }

    public function test_scans_and_unread_pdfs_are_explained(): void
    {
        $this->account();
        $this->analyze((new PdfPages)->page()->row(800, [40 => 'Pagina']))->assertSee('scansione');

        Livewire::test(BankStatementImportForm::class)
            ->set('file', UploadedFile::fake()->createWithContent('conto.pdf', '%PDF-1.4 contenuto'))
            ->call('analyze')->assertSee('non è riuscito a leggere');
    }

    public function test_every_transfer_of_a_slip_is_archived_with_its_pdf(): void
    {
        $known = $this->contact('Mario Rossi', ['role' => 'altro']);

        $form = $this->receipts([$this->slip()->json()])
            ->assertSee('2 bonifici trovati')
            ->assertSee('nome e IBAN non corrispondono')
            ->assertSee('Già in rubrica: Mario Rossi');
        $this->assertSame(0, BankTransfer::count());

        $form->call('save')->assertHasNoErrors()->assertRedirect(route('tesoreria.bonifici'));
        [$first, $second] = BankTransfer::with('media')->orderBy('id')->get();
        $this->assertSame([$known->id, '700.00', '2026-12-03', '4512/1', 'Eseguita'], [$first->billing_contact_id, $first->amount, $first->ordered_on->toDateString(), $first->reference, $first->bank_status]);
        $this->assertSame(self::IBAN, $known->refresh()->iban);
        $this->assertSame(['Fornitore Esempio', 'fornitore', self::OTHER_IBAN], [$second->contact->name, $second->contact->role, $second->contact->iban]);

        // Ogni bonifico ha la sua copia del PDF
        $paths = [$first->media->sole()->file_path, $second->media->sole()->file_path];
        $this->assertNotSame(...$paths);
        Storage::disk(Media::PRIVATE_DISK)->assertExists($paths);
        $this->assertSame('distinta.pdf', $first->media->sole()->file_name);
    }

    public function test_the_same_slip_is_not_archived_twice(): void
    {
        $this->transfer(70000, '2026-12-03', ['reference' => '4512/1']);

        $form = $this->receipts([$this->slip()->json()])
            ->assertSee('già archiviato')
            ->assertSet('drafts.0.include', false)
            ->assertSet('drafts.1.include', true);

        $form->set('drafts.0.include', true)->call('save')->assertHasErrors('drafts.0.reference');
        $this->assertSame(1, BankTransfer::count());

        $form->set('drafts.0.include', false)->call('save')->assertHasNoErrors();
        $this->assertSame(2, BankTransfer::count());
    }

    public function test_an_unreadable_receipt_is_completed_by_hand(): void
    {
        $this->receipts([null])
            ->assertSee('Il PDF è protetto da password')
            ->call('save')->assertHasErrors(['drafts.0.beneficiary_name', 'drafts.0.amount', 'drafts.0.ordered_on'])
            ->set('drafts.0.beneficiary_name', 'Persona Esempio')
            ->set('drafts.0.amount', '50')
            ->set('drafts.0.ordered_on', '2026-12-01')
            ->set('drafts.0.role', '')
            ->call('save')->assertHasNoErrors();

        $this->assertNull(BankTransfer::sole()->billing_contact_id);
        $this->assertSame(1, BankTransfer::sole()->media()->count());
    }

    public function test_a_different_or_own_iban_never_changes_the_contact_silently(): void
    {
        $this->account('Conto Prova', ['iban' => self::OTHER_IBAN]);
        $rossi = $this->contact('Mario Rossi', ['iban' => self::THIRD_IBAN]);
        $supplier = $this->contact('Fornitore Esempio');

        $this->receipts([$this->slip()->json()])
            ->assertSee('ha un IBAN diverso')
            ->assertSee('IBAN di un tuo conto', false)
            ->call('save')->assertHasNoErrors();

        $this->assertSame([self::THIRD_IBAN, null], [$rossi->refresh()->iban, $supplier->refresh()->iban]);
    }

    private const THIRD_IBAN = 'DE89370400440532013000';

    private function analyze(PdfPages $pages): Testable
    {
        return Livewire::test(BankStatementImportForm::class)
            ->set('file', UploadedFile::fake()->createWithContent('conto.pdf', $pages->json()))
            ->call('analyze')->assertHasNoErrors();
    }

    /** @param  list<?string>  $words  null = PDF che il browser non ha letto */
    private function receipts(array $words): Testable
    {
        $form = Livewire::test(BankTransferReceiptsForm::class);

        foreach (array_keys($words) as $index) {
            $form->set("pdfs.{$index}", UploadedFile::fake()->createWithContent('distinta.pdf', "%PDF-1.4\ncontenuto"));
        }

        return $form->call('read', array_map(fn (?string $text) => $text === null ? ['error' => 'Il PDF è protetto da password: salvane una copia senza password e riprova.'] : ['words' => $text], $words))->assertHasNoErrors();
    }

    private function slip(): PdfPages
    {
        return (new PdfPages)->page()
            ->row(800, [40 => 'Numero distinta: 4512'])
            ->row(790, [40 => 'Data esecuzione: 03/12/2026'])
            ->row(780, [40 => 'Stato distinta: Eseguita'])
            ->row(740, [40 => 'Causale', 220 => 'Beneficiario / Riferimenti', 380 => 'Avviso', 430 => 'Esito VOP', 540 => 'Importo'])
            ->row(720, [40 => 'IBAN '.self::IBAN, 220 => 'MARIO ROSSI', 430 => 'Corrisponde', 540 => '700,00'])
            ->row(700, [220 => 'Compenso novembre 2026'])
            ->row(680, [40 => 'IBAN '.self::OTHER_IBAN, 220 => 'FORNITORE ESEMPIO', 430 => 'Non corrisponde', 540 => '1.220,00'])
            ->row(660, [220 => 'Fattura 118/A']);
    }
}

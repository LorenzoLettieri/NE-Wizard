<?php

namespace Tests\Feature\Treasury;

use App\Livewire\Billing\ImportTab;
use App\Livewire\Billing\TransfersTab;
use App\Models\BankStatement;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\Media;
use App\Support\Authorization\PermissionCatalog as P;
use App\Support\Billing\BillingTab;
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

    private const THIRD_IBAN = 'DE89370400440532013000';

    public function test_a_credem_pdf_is_checked_and_imported_with_its_contacts(): void
    {
        BillingSetting::current()->update(['company_name' => 'Azienda Prova Srl']);
        $this->contact('Cliente Noto S.r.l.');

        $tab = $this->review((new PdfPages)
            ->credemStatement('30 settembre 2026', '1.000,00', '3.000,00', [['05/09/2026', ['BONIFICO A CREDITO', 'CLIENTE NOTO SRL ROMA', 'FATT 12/A'], '2.000,00', true]])
            ->credemStatement('31 ottobre 2026', '3.000,00', '2.480,00', [
                ['10/10/2026', ['DISPOSIZIONI TELEMATICHE', 'FORNITORE ESEMPIO SPA', 'FATTURA 7'], '500,00', false],
                ['27/10/2026', ['COMMISSIONI'], '20,00', false],
            ]))
            ->assertSee('Controlla conto.pdf')
            ->assertSee('I conti tornano in tutti i 2 estratti conto: da 1.000,00')
            ->assertSee('Aggiungi in rubrica i contatti nuovi: 1')
            ->assertSee('Aggiorna la giacenza a 2.480,00');
        $this->assertSame(0, BankTransaction::count());

        $tab->call('saveReview')->assertRedirect(route('fatturazione.tab', BillingTab::Transactions));
        $this->assertSame('Contatti aggiunti in rubrica: 1. Movimenti importati: 3. Collegati a fatture o voci: 0. Giacenza aggiornata al 31/10/2026.', session('billing.notice')[0]);
        $statement = BankStatement::sole();
        $this->assertSame(['1000.00', '2480.00', '2026-10-31', 'Conto corrente'], [$statement->opening_balance, $statement->closing_balance, $statement->closing_on->toDateString(), $statement->account->name]);
        $this->assertSame('2480.00', BillingSetting::current()->cash_balance);
        $this->assertSame('fornitore', BillingContact::where('name', 'Fornitore Esempio S.p.A.')->sole()->role);
        $this->assertSame(2, BillingContact::count());
    }

    public function test_the_statement_warns_about_missing_and_wrong_statements(): void
    {
        $this->review((new PdfPages)
            ->credemStatement('31 marzo 2026', '1.000,00', '900,00', [['10/03/2026', ['F24'], '100,00', false]])
            ->credemStatement('30 settembre 2026', '500,00', '450,00', [['10/09/2026', ['F24'], '60,00', false]]))
            ->assertSee('I conti non tornano negli estratti conto al 30/09/2026')
            ->assertSee('Manca qualche estratto conto prima di quello al 30/09/2026');
    }

    public function test_rows_can_be_skipped_or_flipped_before_importing(): void
    {
        $this->review((new PdfPages)->page()
            ->row(800, [40 => 'Data', 200 => 'Descrizione', 480 => 'Importo'])
            ->row(780, [40 => '05/11/2026', 200 => 'Storno', 480 => '30,00'])
            ->row(760, [40 => '06/11/2026', 200 => 'Spesa', 480 => '-20,00'])
            ->row(740, [40 => '07/11/2026', 200 => 'Da saltare', 480 => '-10,00']))
            ->call('setIncluded', 2, false)->call('flip', 0, true)
            ->set('typedBalance', '1.234,50')
            ->call('saveReview')->assertRedirect();

        $this->assertSame(['-30.00', '-20.00'], BankTransaction::orderBy('id')->pluck('amount')->all());
        $this->assertSame('1234.50', BillingSetting::current()->cash_balance);
    }

    public function test_an_invoice_can_be_linked_before_importing(): void
    {
        $due = $this->invoice(['number' => '12'])->dues->sole();
        $tab = $this->review((new PdfPages)->page()
            ->row(800, [40 => 'Data', 200 => 'Descrizione', 480 => 'Importo'])
            ->row(780, [40 => '05/11/2026', 200 => 'Saldo lavori', 480 => '990,00'])
            ->row(760, [40 => '06/11/2026', 200 => 'Spesa', 480 => '-20,00']));

        // L'importo è diverso, quindi non viene proposta: la sceglie la persona e risulta incassata per intero
        $tab->assertSet('links', [])->call('setLink', 0, 'f'.$due->id)->call('saveReview')->assertRedirect();
        $this->assertSame(0, $this->residual($due->invoice->fresh()));
    }

    public function test_an_old_statement_does_not_replace_a_newer_balance(): void
    {
        BillingSetting::current()->update(['cash_balance' => '10.00', 'cash_balance_on' => '2026-12-20']);

        $this->review((new PdfPages)->credemStatement('31 ottobre 2026', '100,00', '80,00', [['10/10/2026', ['F24'], '20,00', false]]))
            ->assertSet('updateBalance', false)->call('saveReview')->assertRedirect();

        $this->assertSame('10.00', BillingSetting::current()->cash_balance);
    }

    public function test_contacts_are_not_added_without_the_permission_or_the_choice(): void
    {
        $pages = fn () => (new PdfPages)->credemStatement('31 ottobre 2026', '100,00', '80,00', [['10/10/2026', ['DISPOSIZIONI TELEMATICHE', 'FORNITORE ESEMPIO'], '20,00', false]]);

        $this->review($pages())->set('addContacts', false)->call('saveReview')->assertRedirect();
        $this->assertSame([1, 0], [BankTransaction::count(), BillingContact::count()]);

        BankStatement::query()->delete();
        $this->actingAs($this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS, P::TESORERIA_EDIT));
        $this->review($pages())->assertDontSee('Aggiungi in rubrica')->set('addContacts', true)->call('saveReview')->assertRedirect();
        $this->assertSame([1, 0], [BankTransaction::count(), BillingContact::count()]);
    }

    public function test_scans_and_unread_pdfs_are_explained(): void
    {
        $this->review((new PdfPages)->page()->row(800, [40 => 'Pagina']))->assertSet('reviewHash', null)->assertSee('scansione');

        Livewire::test(ImportTab::class)
            ->set('statementFile', UploadedFile::fake()->createWithContent('conto.pdf', '%PDF-1.4 contenuto'))
            ->call('review')->assertSet('reviewHash', null)->assertSee('non è riuscito a leggere');
    }

    /** Come nel pacchetto, le ricevute scelte insieme si controllano una alla volta */
    public function test_every_transfer_of_a_slip_is_archived_with_its_pdf(): void
    {
        $known = $this->contact('Mario Rossi', ['role' => 'altro']);

        $tab = $this->receipts([$this->slip()->json()])
            ->assertSet('form.beneficiary_name', 'MARIO ROSSI')
            ->assertSee('Già in rubrica: Mario Rossi. Aggiungo l\'IBAN.');
        $this->assertSame(0, BankTransfer::count());

        $tab->call('archive')->assertSet('formError', null)
            ->assertSet('form.amount', '1220,00')
            ->assertSee('La banca segnala che nome e IBAN non corrispondono.')
            ->call('archive')->assertSet('form', null)->assertSee('Bonifici archiviati: 2.');

        [$first, $second] = BankTransfer::with('media')->orderBy('id')->get();
        $this->assertSame([$known->id, '700.00', '2026-12-03', '4512/1', 'Eseguita'], [$first->billing_contact_id, $first->amount, $first->ordered_on->toDateString(), $first->reference, $first->bank_status]);
        $this->assertSame(self::IBAN, $known->refresh()->iban);
        $this->assertSame(['fornitore', self::OTHER_IBAN, true], [$second->contact->role, $second->contact->iban, $second->payee_mismatch]);

        // Ogni bonifico ha la sua copia del PDF
        $paths = [$first->media->sole()->file_path, $second->media->sole()->file_path];
        $this->assertNotSame(...$paths);
        Storage::disk(Media::PRIVATE_DISK)->assertExists($paths);
        $this->assertSame('Bonifico 2026-12-03 MARIO ROSSI.pdf', $first->media->sole()->file_name);
    }

    public function test_the_same_slip_is_not_archived_twice(): void
    {
        $this->transfer(70000, '2026-12-03', ['reference' => '4512/1']);

        $tab = $this->receipts([$this->slip()->json()])
            ->assertSee('Ne hai già archiviato uno uguale')
            ->call('archive')->assertSee('Questo bonifico è già archiviato: stesso CRO, TRN o numero distinta.');
        $this->assertSame(1, BankTransfer::count());

        $tab->call('skip')->assertSet('form.reference', '4512/2')->call('archive')->assertSee('Bonifici archiviati: 1.');
        $this->assertSame(2, BankTransfer::count());
    }

    public function test_an_unreadable_receipt_is_completed_by_hand(): void
    {
        $this->receipts([null])
            ->assertSee('Il PDF è protetto da password')
            ->call('archive')->assertSet('formError', 'Scrivi il beneficiario.')
            ->set('form.beneficiary_name', 'Persona Esempio')
            ->call('archive')->assertSet('formError', 'L\'importo non è valido.')
            ->set('form.amount', '50')
            ->set('form.iban', 'IT60X0542811101000000123457')
            ->set('form.ordered_on', '2026-12-01')
            ->set('form.role', '')
            ->call('archive')->assertSee('L\'IBAN non è valido')
            ->set('form.iban', '')
            ->call('archive')->assertSet('form', null);

        $this->assertNull(BankTransfer::sole()->billing_contact_id);
        $this->assertSame(1, BankTransfer::sole()->media()->count());
    }

    public function test_a_different_or_own_iban_never_changes_the_contact_silently(): void
    {
        $this->account('Conto Prova', ['iban' => self::OTHER_IBAN]);
        $rossi = $this->contact('Mario Rossi', ['iban' => self::THIRD_IBAN]);
        $supplier = $this->contact('Fornitore Esempio');

        $this->receipts([$this->slip()->json()])
            ->assertSee('in rubrica ha un IBAN diverso')
            ->call('archive')
            ->assertSee('questo è l\'IBAN del tuo conto')
            ->call('archive')->assertSet('form', null);

        $this->assertSame([self::THIRD_IBAN, null], [$rossi->refresh()->iban, $supplier->refresh()->iban]);
    }

    public function test_the_iban_changes_when_the_person_confirms_it(): void
    {
        $rossi = $this->contact('Mario Rossi', ['iban' => self::THIRD_IBAN]);

        $this->receipts([$this->slip()->json()])->set('form.update_iban', true)->call('archive')->assertSet('formError', null);

        $this->assertSame(self::IBAN, $rossi->refresh()->iban);
    }

    public function test_readers_cannot_archive_receipts(): void
    {
        $this->actingAs($this->userWith(P::FATTURE_ACCESS, P::TESORERIA_ACCESS));

        Livewire::test(TransfersTab::class)->assertOk()->call('read', [])->assertForbidden();
        Livewire::test(TransfersTab::class)->call('archive')->assertForbidden();
    }

    private function review(PdfPages $pages): Testable
    {
        return Livewire::test(ImportTab::class)
            ->set('statementFile', UploadedFile::fake()->createWithContent('conto.pdf', $pages->json()))
            ->call('review');
    }

    /** @param  list<?string>  $words  null = PDF che il browser non ha letto */
    private function receipts(array $words): Testable
    {
        $tab = Livewire::test(TransfersTab::class);

        foreach (array_keys($words) as $index) {
            $tab->set("pdfs.{$index}", UploadedFile::fake()->createWithContent('distinta.pdf', "%PDF-1.4\ncontenuto"));
        }

        return $tab->call('read', array_map(fn (?string $text) => $text === null ? ['error' => 'Il PDF è protetto da password: salvane una copia senza password e riprova.'] : ['words' => $text], $words));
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

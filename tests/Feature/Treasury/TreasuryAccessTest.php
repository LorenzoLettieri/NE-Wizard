<?php

namespace Tests\Feature\Treasury;

use App\Livewire\BankAccountsManager;
use App\Livewire\BankAccountsOverview;
use App\Livewire\BankStatementImportForm;
use App\Livewire\BankTransactionForm;
use App\Livewire\BankTransactionsTable;
use App\Livewire\BankTransferForm;
use App\Livewire\BankTransferReceiptsForm;
use App\Livewire\BankTransfersTable;
use App\Livewire\BillingContactForm;
use App\Livewire\CashForecastBoard;
use App\Livewire\ExpenseCategoriesManager;
use App\Livewire\LateInterestRatesManager;
use App\Livewire\MatchProposals;
use App\Livewire\OwnersWithdrawalSimulator;
use App\Livewire\PartyAnalysis;
use App\Livewire\TreasuryStats;
use App\Models\Media;
use App\Services\Treasury\TransactionMatching;
use App\Support\Authorization\PermissionCatalog as P;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\BuildsInvoices;

class TreasuryAccessTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    private const INVOICES_ONLY = [P::FATTURE_ACCESS, P::FATTURE_EDIT, P::FATTURE_IMPORT, P::FATTURE_DELETE, P::FATTURE_EXPORT];

    private const READER = [P::FATTURE_ACCESS, P::TESORERIA_ACCESS];

    private const EDITOR = [P::FATTURE_ACCESS, P::TESORERIA_ACCESS, P::TESORERIA_EDIT];

    public function test_pages_follow_the_permissions(): void
    {
        $transfer = $this->transfer(5000);
        $read = [route('tesoreria.movimenti'), route('tesoreria.bonifici'), route('tesoreria.previsione'), route('reports.tesoreria'), route('reports.clienti-fornitori')];
        $edit = [route('tesoreria.import'), route('tesoreria.bonifici.import'), route('tesoreria.bonifici.create'), route('tesoreria.bonifici.edit', $transfer), route('fatture.impostazioni')];

        foreach ([...$read, ...$edit] as $url) {
            $this->actingAs($this->admin())->get($url)->assertOk();
            $this->actingAs($this->userWith())->get($url)->assertForbidden();
            $this->actingAs($this->userWith(...self::EDITOR))->get($url)->assertOk();
        }

        foreach ($read as $url) {
            $this->actingAs($this->userWith(...self::INVOICES_ONLY))->get($url)->assertForbidden();
            $this->actingAs($this->userWith(...self::READER))->get($url)->assertOk();
        }

        foreach ($edit as $url) {
            $this->actingAs($this->userWith(...self::READER))->get($url)->assertForbidden();
        }

        $this->actingAs($this->userWith(...self::READER))->delete(route('tesoreria.bonifici.delete', $transfer))->assertForbidden();
        $this->actingAs($this->userWith(...self::EDITOR))->delete(route('tesoreria.bonifici.delete', $transfer))->assertRedirect();
        $this->assertModelMissing($transfer);
    }

    public function test_components_check_the_permission_by_themselves(): void
    {
        foreach ([BankTransactionsTable::class, BankTransfersTable::class, BankAccountsOverview::class, CashForecastBoard::class, TreasuryStats::class, PartyAnalysis::class] as $component) {
            Livewire::actingAs($this->userWith(...self::INVOICES_ONLY))->test($component)->assertForbidden();
            Livewire::actingAs($this->userWith(...self::READER))->test($component)->assertOk();
        }

        foreach ([BankStatementImportForm::class, BankTransactionForm::class, BankTransferForm::class, BankTransferReceiptsForm::class, MatchProposals::class, BankAccountsManager::class, ExpenseCategoriesManager::class, LateInterestRatesManager::class] as $component) {
            Livewire::actingAs($this->userWith(...self::READER))->test($component)->assertForbidden();
            Livewire::actingAs($this->userWith(...self::EDITOR))->test($component)->assertOk();
        }
    }

    /** La tesoreria da sola non basta: il prelievo dei soci ha il suo permesso */
    public function test_owners_withdrawal_needs_its_own_permission(): void
    {
        $owner = $this->userWith(...self::READER, ...[P::TESORERIA_SOCI]);
        $url = route('reports.prelievo-soci');

        $this->actingAs($this->userWith(...self::EDITOR))->get($url)->assertForbidden();
        $this->actingAs($this->userWith(...self::EDITOR))->get(route('reports.tesoreria'))->assertOk()->assertDontSee('Prelievo soci');
        $this->actingAs($owner)->get($url)->assertOk()->assertDontSee('Ricorda questi valori');
        $this->actingAs($this->admin())->get($url)->assertOk()->assertSee('Ricorda questi valori');
        Livewire::actingAs($this->userWith(...self::EDITOR))->test(OwnersWithdrawalSimulator::class)->assertForbidden();
        Livewire::actingAs($owner)->test(OwnersWithdrawalSimulator::class)->call('save')->assertForbidden();
    }

    public function test_tesoreria_alone_does_not_open_anything(): void
    {
        $this->actingAs($this->userWith(P::TESORERIA_ACCESS, P::TESORERIA_EDIT))->get(route('tesoreria.movimenti'))->assertForbidden();
        $this->assertEqualsCanonicalizing(self::EDITOR, P::withImplied([P::TESORERIA_EDIT]));
        $this->assertEqualsCanonicalizing([...self::READER, P::TESORERIA_SOCI], P::withImplied([P::TESORERIA_SOCI]));
    }

    public function test_a_reader_cannot_delete_a_statement(): void
    {
        $statement = $this->statement();

        Livewire::actingAs($this->userWith(...self::READER))->test(BankAccountsOverview::class)->call('deleteStatement', $statement->id)->assertForbidden();
        $this->assertModelExists($statement);
        Livewire::actingAs($this->userWith(...self::EDITOR))->test(BankAccountsOverview::class)->call('deleteStatement', $statement->id)->assertOk();
        $this->assertModelMissing($statement);
    }

    /** Criterio di accettazione: con i soli permessi delle fatture non arriva nessun dato della banca */
    public function test_invoice_users_never_receive_bank_data(): void
    {
        $contact = $this->contact('Cliente Prova Srl', ['iban' => self::IBAN]);
        $due = $this->invoice()->dues->sole();
        $transaction = $this->transaction(100000, description: 'DESCRIZIONE RISERVATA');
        app(TransactionMatching::class)->match($transaction, [$due->id => 100000]);
        $user = $this->userWith(...self::INVOICES_ONLY);

        foreach (['fatture.table', 'fatture.scadenze', 'fatture.contatti', 'fatture.impostazioni', 'reports.fatturato'] as $route) {
            $html = $this->actingAs($user)->get(route($route))->assertOk()->assertDontSee('RISERVATA')->getContent();
            $this->assertStringNotContainsString('tesoreria', $html, $route);
        }

        $form = Livewire::actingAs($user)->test(BillingContactForm::class)->call('edit', $contact->id)->assertSet('iban', null)->assertDontSee('IBAN');
        $this->assertStringNotContainsString('0542811101000000123456', json_encode($form->snapshot));
        Livewire::actingAs($user)->test(\App\Livewire\InvoicePaymentForm::class)->call('open', $due->id)->assertSee('dalla banca')->assertDontSee('RISERVATA');
    }

    public function test_only_treasury_editors_can_change_an_iban(): void
    {
        $contact = $this->contact('Fornitore', ['iban' => self::IBAN]);

        Livewire::actingAs($this->userWith(...self::INVOICES_ONLY))->test(BillingContactForm::class)
            ->call('edit', $contact->id)->set('iban', self::OTHER_IBAN)->set('city', 'Roma')->call('save')->assertHasNoErrors();
        $this->assertSame([self::IBAN, 'Roma'], [$contact->refresh()->iban, $contact->city]);

        Livewire::actingAs($this->userWith(P::FATTURE_EDIT, ...self::EDITOR))->test(BillingContactForm::class)
            ->call('edit', $contact->id)->assertSet('iban', 'IT60 X054 2811 1010 0000 0123 456')
            ->set('iban', 'IT60X0542811101000000123457')->call('save')->assertHasErrors('iban')
            ->set('iban', 'it51 x030 0203 2800 0040 0162 854')->call('save')->assertHasNoErrors();
        $this->assertSame(self::OTHER_IBAN, $contact->refresh()->iban);
    }

    public function test_ibans_are_encrypted_searchable_and_hidden(): void
    {
        $contact = $this->contact('Fornitore', ['iban' => 'it60 x054 2811 1010 0000 0123 456']);
        $raw = $contact->getConnection()->table('billing_contacts')->where('id', $contact->id)->first();

        $this->assertStringNotContainsString('0542811101000000123456', $raw->iban.$raw->iban_hash);
        $this->assertSame(self::IBAN, $contact->iban);
        $this->assertTrue($contact->newQuery()->whereIban('IT60 X0542811101000000123456')->sole()->is($contact));
        $this->assertArrayNotHasKey('iban', $contact->toArray());

        $contact->update(['iban' => null]);
        $this->assertNull($contact->refresh()->iban_hash);
    }

    public function test_transfer_receipts_require_the_treasury(): void
    {
        Storage::fake(Media::PRIVATE_DISK);
        Storage::disk(Media::PRIVATE_DISK)->put('bank_transfers_media/ricevuta.pdf', 'contenuto');
        $media = $this->transfer(5000)->media()->create(['file_path' => 'bank_transfers_media/ricevuta.pdf', 'file_name' => 'ricevuta.pdf', 'mime_type' => 'application/pdf', 'size' => 9]);

        $this->actingAs($this->userWith(...self::INVOICES_ONLY))->get(route('media.download', $media))->assertForbidden();
        $this->actingAs($this->userWith(...self::READER))->get(route('media.download', $media))->assertOk()->assertDownload('ricevuta.pdf');

        $url = route('media.uploads.process', ['context' => 'bank_transfer', 'form_token' => 'nuovo']);
        $headers = ['Upload-Length' => '9', 'Upload-Name' => 'ricevuta.pdf'];
        $this->actingAs($this->userWith(...self::READER))->post($url, [], $headers)->assertForbidden();
        $this->actingAs($this->userWith(...self::EDITOR))->post($url, [], $headers)->assertSuccessful();
    }
}

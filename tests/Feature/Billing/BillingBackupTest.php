<?php

namespace Tests\Feature\Billing;

use App\Livewire\Billing\CompanyTab;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\BillingContact;
use App\Models\Company;
use App\Models\Invoice;
use App\Models\Media;
use App\Models\PlannedExpense;
use App\Models\RecurringExpense;
use App\Models\User;
use App\Services\Billing\Backup\BackupFile;
use App\Services\Billing\Backup\BackupRestorer;
use App\Services\Billing\Backup\BackupWriter;
use App\Services\Billing\Backup\ModuleTables;
use App\Services\Billing\BillingException;
use App\Services\Treasury\TransactionMatching;
use App\Support\Authorization\PermissionCatalog as P;
use App\Support\Billing\BillingTab;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Treasury\BuildsTreasury;
use ZipArchive;

class BillingBackupTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    /** @var list<string> */
    private array $paths = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Media::PRIVATE_DISK);
    }

    protected function tearDown(): void
    {
        array_map(fn (string $path) => is_file($path) && unlink($path), $this->paths);
        parent::tearDown();
    }

    public function test_a_copy_brings_everything_back(): void
    {
        $user = $this->admin();
        $this->fillModule($user);
        $path = $this->save();
        $before = $this->tables($path);
        $otherMedia = Media::create(['mediable_type' => 'App\Models\Work', 'mediable_id' => 1, 'file_path' => 'works_media/foto.jpg', 'file_name' => 'foto.jpg', 'mime_type' => 'image/jpeg', 'size' => 1]);
        $oldPath = BankTransfer::sole()->media()->sole()->file_path;

        // Dopo la copia i dati cambiano: una modifica, un'eliminazione e un'aggiunta
        BankTransfer::query()->update(['amount' => '1.00']);
        Invoice::where('number', '2')->sole()->dues()->delete();
        $this->contact('Contatto aggiunto dopo');

        app(BackupRestorer::class)->restore(BackupFile::open($path));

        $this->assertEquals($before, $this->tables($this->save()));
        $this->assertSame(self::IBAN, BankAccount::sole()->iban);
        $this->assertTrue(BillingContact::query()->whereIban(self::OTHER_IBAN)->exists());
        $this->assertSame('1', Invoice::where('document_type', 'TD04')->sole()->creditedInvoice->number);

        // L'allegato torna leggibile e il file vecchio non resta sul disco
        $media = BankTransfer::sole()->media()->sole();
        $this->assertSame('contenuto della ricevuta', Storage::disk(Media::PRIVATE_DISK)->get($media->file_path));
        $this->assertSame('ricevuta.pdf', $media->file_name);
        Storage::disk(Media::PRIVATE_DISK)->assertMissing($oldPath);
        $this->assertModelExists($otherMedia);
    }

    public function test_every_module_table_is_in_the_copy(): void
    {
        $prefixes = '/^(billing_|invoice|bank_|expense_|recurring_|planned_|late_)/';
        $tables = array_filter(array_map(fn (array $table) => $table['name'], Schema::getTables(Schema::getCurrentSchemaListing())), fn (string $name) => preg_match($prefixes, $name) === 1);

        $this->assertEqualsCanonicalizing($tables, array_keys(ModuleTables::LABELS));
    }

    public function test_links_to_missing_users_and_companies_are_dropped(): void
    {
        $user = $this->admin();
        $company = Company::create(['name' => 'Impresa Prova']);
        $this->contact('Cliente Prova Srl', ['company_id' => $company->id]);
        $this->transfer(5000, attributes: ['user_id' => $user->id]);
        $path = $this->save();
        $company->delete();
        $user->delete();

        app(BackupRestorer::class)->restore(BackupFile::open($path));

        $this->assertNull(BillingContact::sole()->company_id);
        $this->assertNull(BankTransfer::sole()->user_id);
    }

    public function test_an_invalid_copy_changes_nothing(): void
    {
        $this->fillModule($this->admin());
        $path = $this->save();
        $before = $this->tables($path);
        $files = Storage::disk(Media::PRIVATE_DISK)->allFiles();

        // Una rata che rimanda a una fattura inesistente
        $broken = $this->rewrite($path, function (array $data): array {
            $data['tables']['invoice_dues'][0]['invoice_id'] = 9999;

            return $data;
        });

        try {
            app(BackupRestorer::class)->restore(BackupFile::open($broken));
            $this->fail('La copia non valida è stata accettata.');
        } catch (BillingException $exception) {
            $this->assertStringContainsString('non è stato cambiato nulla', $exception->getMessage());
        }

        $this->assertEquals($before, $this->tables($this->save()));
        $this->assertSame($files, Storage::disk(Media::PRIVATE_DISK)->allFiles());
    }

    public function test_other_files_are_refused(): void
    {
        $path = $this->save();
        $refused = [
            'non è uno zip' => $this->file('testo'),
            'altro formato' => $this->rewrite($path, fn (array $data) => ['format' => 'altro'] + $data),
            'versione futura' => $this->rewrite($path, fn (array $data) => ['version' => 99] + $data),
            'tabella mancante' => $this->rewrite($path, function (array $data): array {
                unset($data['tables']['invoices']);

                return $data;
            }),
            'allegato di un altro modulo' => $this->rewrite($path, fn (array $data) => ['attachments' => [['id' => 1, 'mediable_type' => User::class, 'mediable_id' => 1, 'file_name' => 'x']]] + $data),
        ];

        foreach ($refused as $case => $file) {
            try {
                BackupFile::open($file);
                $this->fail("Accettato: {$case}");
            } catch (BillingException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_restoring_from_the_page_shows_the_copy_before_replacing_the_data(): void
    {
        $this->contact('Contatto nella copia');
        $path = $this->save();
        BillingContact::query()->delete();

        $page = Livewire::actingAs($this->admin())->test(CompanyTab::class)
            ->set('copy', UploadedFile::fake()->createWithContent('copia.zip', (string) file_get_contents($path)))
            ->assertHasNoErrors()
            ->assertSee('Copia del 28/12/2026: contatti 1, movimenti della banca 0, bonifici 0, fatture ricevute 0, fatture emesse 0, PDF 0.')
            ->assertSee('Sostituisce tutti i dati presenti ora, per tutti gli utenti.');
        $this->assertSame(0, BillingContact::count());

        $page->call('restore')->assertSet('notice', 'Copia ricaricata.')->assertSet('found', null);
        $this->assertSame('Contatto nella copia', BillingContact::sole()->name);

        // Un altro file non apre nemmeno la domanda
        $page->set('copy', UploadedFile::fake()->createWithContent('altro.json', '{"a":1}'))->assertSet('found', null)->assertSet('noticeIsError', true)
            ->call('restore');
        $this->assertSame(1, BillingContact::count());
    }

    public function test_only_who_can_do_everything_can_copy_the_data(): void
    {
        $all = [P::FATTURE_ACCESS, P::FATTURE_EDIT, P::FATTURE_IMPORT, P::FATTURE_DELETE, P::FATTURE_EXPORT, P::TESORERIA_ACCESS, P::TESORERIA_EDIT, P::TESORERIA_SOCI];
        $this->actingAs($this->userWith(...$all))->get(route('fatturazione.copia'))->assertOk()->assertDownload('Copia dati NEwizard 2026-12-28.zip');
        $this->actingAs($this->userWith(...$all))->get(BillingTab::Company->url())->assertOk()->assertSee('Salva una copia');

        foreach (array_slice($all, 1) as $missing) {
            $user = $this->userWith(...array_diff($all, [$missing]));
            $this->actingAs($user)->get(route('fatturazione.copia'))->assertForbidden();

            if (BillingTab::Company->isOpenTo($user)) {
                Livewire::actingAs($user)->test(CompanyTab::class)->assertDontSee('Salva una copia')->call('restore')->assertForbidden();
            }
        }

        $this->assertTrue(BillingTab::Company->isOpenTo($this->userWith(P::FATTURE_ACCESS, P::FATTURE_EDIT)));
    }

    public function test_commands_save_and_restore(): void
    {
        $this->contact();
        $path = $this->paths[] = sys_get_temp_dir().'/copia_'.uniqid().'.zip';

        $this->artisan('fatturazione:copia', ['file' => $path])->assertSuccessful();
        $this->artisan('fatturazione:copia', ['file' => $path])->assertFailed();
        BillingContact::query()->delete();
        $this->artisan('fatturazione:ripristina', ['file' => $path])->expectsConfirmation('Cancellare i dati attuali della Fatturazione e sostituirli con questi?', 'no')->assertSuccessful();
        $this->assertSame(0, BillingContact::count());
        $this->artisan('fatturazione:ripristina', ['file' => $path, '--force' => true])->assertSuccessful();
        $this->assertSame(1, BillingContact::count());
    }

    private function fillModule(User $user): void
    {
        $this->account('Conto Prova', ['iban' => self::IBAN]);
        $supplier = $this->contact('Fornitore Prova', ['role' => 'fornitore', 'iban' => self::OTHER_IBAN]);
        // La nota viene prima della fattura a cui rimanda: ricaricandola la fattura non c'è ancora
        $note = $this->invoice(['number' => '3', 'documentType' => 'TD04']);
        $invoice = $this->invoice(['number' => '1']);
        $this->invoice(['number' => '2']);
        $note->forceFill(['credited_invoice_id' => $invoice->id])->save();
        app(TransactionMatching::class)->connect($this->transaction(100000), 'f'.$invoice->dues()->first()->id);
        $spent = $this->transaction(-5000, description: 'STIPENDI');
        $transfer = $this->transfer(5000, attributes: ['billing_contact_id' => $supplier->id, 'bank_transaction_id' => $spent->id, 'user_id' => $user->id]);
        Storage::disk(Media::PRIVATE_DISK)->put('bank_transfers_media/vecchio.pdf', 'contenuto della ricevuta');
        $transfer->media()->create(['file_path' => 'bank_transfers_media/vecchio.pdf', 'file_name' => 'ricevuta.pdf', 'mime_type' => 'application/pdf', 'size' => 24]);
        $rent = RecurringExpense::create(['name' => 'Affitto', 'amount' => '800', 'day_of_month' => 5]);
        DB::table('recurring_expense_months')->insert(['recurring_expense_id' => $rent->id, 'month' => '2026-12-01', 'paid' => true]);
        PlannedExpense::create(['description' => 'Computer', 'amount' => '900', 'planned_on' => '2027-01-10']);
        $this->assertSame(2, BankTransaction::count());
    }

    private function save(): string
    {
        $this->paths[] = $path = (string) tempnam(sys_get_temp_dir(), 'copia');
        app(BackupWriter::class)->write($path);

        return $path;
    }

    private function tables(string $path): array
    {
        return BackupFile::open($path)->tables;
    }

    /** @param  callable(array): array  $change */
    private function rewrite(string $path, callable $change): string
    {
        $copy = $this->file((string) file_get_contents($path));
        $zip = new ZipArchive;
        $zip->open($copy);
        $zip->addFromString(BackupFile::DATA, json_encode($change(json_decode($zip->getFromName(BackupFile::DATA), true))));
        $zip->close();

        return $copy;
    }

    private function file(string $content): string
    {
        $this->paths[] = $path = (string) tempnam(sys_get_temp_dir(), 'copia');
        file_put_contents($path, $content);

        return $path;
    }
}

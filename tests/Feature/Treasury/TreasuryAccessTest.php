<?php

namespace Tests\Feature\Treasury;

use App\Livewire\BankAccountsManager;
use App\Livewire\Billing\AnalysisTab;
use App\Livewire\Billing\CashFlowTab;
use App\Livewire\Billing\ImportTab;
use App\Livewire\Billing\RecurringTab;
use App\Livewire\Billing\TransactionsTab;
use App\Livewire\Billing\TransfersTab;
use App\Livewire\ExpenseCategoriesManager;
use App\Models\Media;
use App\Models\User;
use App\Support\Authorization\PermissionCatalog as P;
use App\Support\Billing\BillingTab;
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

    public function test_tabs_and_pages_follow_the_permissions(): void
    {
        $open = fn (User $user): array => array_map(fn (BillingTab $tab) => $tab->value, BillingTab::openTo($user));
        $read = [BillingTab::CashFlow, BillingTab::Recurring, BillingTab::Transactions, BillingTab::Transfers, BillingTab::Analysis];

        foreach ($read as $tab) {
            $this->assertNotContains($tab->value, $open($this->userWith(...self::INVOICES_ONLY)));
            $this->assertContains($tab->value, $open($this->userWith(...self::READER)));
        }

        // L'estratto conto si importa solo con la modifica
        $this->assertNotContains(BillingTab::Import->value, $open($this->userWith(...self::READER)));
        $this->assertContains(BillingTab::Import->value, $open($this->userWith(...self::EDITOR)));

        foreach ([[self::INVOICES_ONLY, 403], [self::READER, 403], [self::EDITOR, 200]] as [$permissions, $status]) {
            $this->actingAs($this->userWith(...$permissions))->get(route('fatturazione.impostazioni'))->assertStatus($status);
        }
    }

    public function test_components_check_the_permission_by_themselves(): void
    {
        foreach ([CashFlowTab::class, RecurringTab::class, TransactionsTab::class, TransfersTab::class, AnalysisTab::class] as $component) {
            Livewire::actingAs($this->userWith(...self::INVOICES_ONLY))->test($component)->assertForbidden();
            Livewire::actingAs($this->userWith(...self::READER))->test($component)->assertOk();
        }

        foreach ([ImportTab::class, BankAccountsManager::class, ExpenseCategoriesManager::class] as $component) {
            Livewire::actingAs($this->userWith(...self::READER))->test($component)->assertForbidden();
            Livewire::actingAs($this->userWith(...self::EDITOR))->test($component)->assertOk();
        }
    }

    public function test_permissions_bring_the_ones_they_need(): void
    {
        $this->assertEqualsCanonicalizing(self::EDITOR, P::withImplied([P::TESORERIA_EDIT]));
        $this->assertEqualsCanonicalizing([...self::READER, P::TESORERIA_SOCI], P::withImplied([P::TESORERIA_SOCI]));
    }

    /** Chi importa solo le fatture apre "Importa" ma non vede e non tocca gli estratti conto */
    public function test_who_imports_invoices_does_not_reach_the_statements(): void
    {
        $statement = $this->transaction(-100, description: 'RISERVATO')->statement;
        $tab = fn () => Livewire::actingAs($this->userWith(...self::INVOICES_ONLY))->test(ImportTab::class);

        $tab()->assertOk()->assertDontSee('conto.csv');
        $tab()->call('askDelete', $statement->id)->assertForbidden();
        $tab()->call('review')->assertForbidden();
        $tab()->call('chooseAccount', $statement->bank_account_id)->assertForbidden();

        Livewire::actingAs($this->userWith(...self::EDITOR))->test(ImportTab::class)->assertSee('conto.csv')->call('askDelete', $statement->id)->call('deleteStatement');
        $this->assertModelMissing($statement);
    }

    public function test_transfers_are_changed_only_by_editors(): void
    {
        $transfer = $this->transfer(5000);
        $reader = fn () => Livewire::actingAs($this->userWith(...self::READER))->test(TransfersTab::class);

        $reader()->assertSee('Mario Rossi')->call('setCounted', $transfer->id, false)->assertForbidden();
        $reader()->call('askDelete', $transfer->id)->assertForbidden();

        $editor = Livewire::actingAs($this->userWith(...self::EDITOR))->test(TransfersTab::class)->call('setCounted', $transfer->id, false);
        $this->assertFalse($transfer->refresh()->count_in_forecast);
        $editor->call('askDelete', $transfer->id)->call('delete');
        $this->assertModelMissing($transfer);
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
    }
}

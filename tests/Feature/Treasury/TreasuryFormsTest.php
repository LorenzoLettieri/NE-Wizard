<?php

namespace Tests\Feature\Treasury;

use App\Livewire\BankAccountsManager;
use App\Livewire\BankAccountsOverview;
use App\Livewire\BankStatementImportForm;
use App\Livewire\BankTransactionForm;
use App\Livewire\BankTransactionsTable;
use App\Livewire\BankTransferForm;
use App\Livewire\ExpenseCategoriesManager;
use App\Livewire\MatchProposals;
use App\Models\BankAccount;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\ExpenseCategory;
use App\Models\ExpenseCategoryRule;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Illuminate\Http\UploadedFile;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingTestCase;
use Tests\Feature\Billing\BuildsInvoices;

class TreasuryFormsTest extends BillingTestCase
{
    use BuildsInvoices;
    use BuildsTreasury;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
    }

    public function test_import_shows_a_preview_and_saves_on_confirmation(): void
    {
        $this->account();
        $form = Livewire::test(BankStatementImportForm::class)
            ->set('file', $this->upload($this->csv([['02/12/2026', 'STIPENDI', '-1.500,00'], ['05/12/2026', 'Da CLIENTE', '2.000,00']], '1.000,00', '1.500,00')))
            ->call('analyze')
            ->assertHasNoErrors()
            ->assertSee('I conti tornano')
            ->assertSee('Stipendi');
        $this->assertSame(0, BankTransaction::count());

        $form->call('apply')->assertSee('2 movimenti importati');
        $this->assertSame(2, BankTransaction::count());

        // Lo stesso file non ha più nulla da importare
        $form->call('cancel')
            ->set('file', $this->upload($this->csv([['02/12/2026', 'STIPENDI', '-1.500,00']])))
            ->call('analyze')->assertSee('Già presenti')
            ->call('apply')->assertSee('già presenti');
        $this->assertSame(2, BankTransaction::count());

        $form->set('forced', ['0'])->call('apply')->assertSee('1 movimento importato');
        $this->assertSame(3, BankTransaction::count());
    }

    public function test_import_warns_when_the_balances_do_not_add_up(): void
    {
        $this->account();
        Livewire::test(BankStatementImportForm::class)
            ->set('file', $this->upload($this->csv([['02/12/2026', 'Uno', '-10,00']], '100,00', '80,00')))
            ->call('analyze')
            ->assertSee('I conti non tornano');
    }

    public function test_import_asks_columns_and_direction_when_unsure(): void
    {
        $this->account();
        Livewire::test(BankStatementImportForm::class)
            ->set('file', $this->upload("Quando;Cosa;Quanto\n02/12/2026;Spesa;10,00"))
            ->call('analyze')
            ->assertSee('Indica le colonne del file')
            ->call('useColumns')->assertHasErrors('columns')
            ->set('columns.date', '0')->set('columns.description', '1')->set('columns.amount', '2')
            ->call('useColumns')->assertHasNoErrors()
            ->assertSee('non dice se sono entrate o uscite')
            ->call('apply')->assertSet('resultMessage', null)
            ->set('allAmounts', 'out')
            ->set('closing_balance', '250.50')
            ->call('apply')->assertSee('1 movimento importato');

        $this->assertSame(['-10.00', 'Spesa'], [BankTransaction::sole()->amount, BankTransaction::sole()->description]);
        $this->assertSame('250.50', BankTransaction::sole()->statement->closing_balance);
    }

    public function test_import_needs_an_account_and_refuses_other_files(): void
    {
        Livewire::test(BankStatementImportForm::class)->assertSee('aggiungi il conto');

        $this->account();
        $this->account('Secondo');
        Livewire::test(BankStatementImportForm::class)
            ->assertSet('bank_account_id', null)
            ->set('file', UploadedFile::fake()->create('conto.docx', 10))->assertHasErrors('file')
            ->call('analyze')->assertHasErrors(['bank_account_id', 'file']);
    }

    public function test_strong_proposals_are_preselected_and_nothing_is_paid_without_confirmation(): void
    {
        $strong = $this->invoice(['number' => '7'])->dues->sole();
        $weak = $this->invoice(['number' => '8', 'totalCents' => 30000])->dues->sole();
        $first = $this->transaction(100000, description: 'Da CLIENTE PROVA fatt 7');
        $second = $this->transaction(30000, description: 'Bonifico');
        $transfer = $this->transfer(5000);
        $expense = $this->transaction(-5000);

        $panel = Livewire::test(MatchProposals::class)
            ->assertSet('selected', ["f{$first->id}", "b{$transfer->id}"])
            ->assertSee('Solo importo');
        $this->assertSame(0, InvoicePayment::count());

        $panel->call('confirm')->assertDispatched('bank-transactions-changed');
        $this->assertSame([0, 30000], [$strong->refresh()->residualCents(), $weak->refresh()->residualCents()]);
        $this->assertSame($expense->id, $transfer->refresh()->bank_transaction_id);

        $panel->assertSet('selected', [])->set('selected', ["f{$second->id}", 'f999', 'x'])->call('confirm');
        $this->assertSame(0, $weak->refresh()->residualCents());
    }

    public function test_a_movement_is_matched_by_hand_for_part_of_the_amount(): void
    {
        $due = $this->invoice(['number' => '7'])->dues->sole();
        $transaction = $this->transaction(50000, description: 'Da CLIENTE PROVA acconto fatt 7');

        $form = Livewire::test(BankTransactionForm::class)->call('open', $transaction->id)
            ->assertSee('citata')
            ->call('toggleDue', $due->id)->assertSet("amounts.{$due->id}", '500.00')
            ->set("amounts.{$due->id}", '600')->call('match')->assertHasErrors('form')
            ->set("amounts.{$due->id}", '500')->call('match')->assertHasNoErrors();
        $this->assertSame(50000, $due->refresh()->residualCents());
        $this->assertSame([$transaction->id], BankTransaction::linked()->pluck('id')->all());

        $form->call('removePayment', $due->payments()->sole()->id)->assertHasNoErrors();
        $this->assertSame(100000, $due->refresh()->residualCents());
    }

    public function test_search_filters_the_dues_and_keeps_the_chosen_ones(): void
    {
        $chosen = $this->invoice(['number' => 'SCELTA-1'])->dues->sole();
        $this->invoice(['number' => 'ALTRA-2', 'contactId' => $this->contact('Beta Spa')->id]);
        $this->invoice(['number' => 'TERZA-3']);

        Livewire::test(BankTransactionForm::class)->call('open', $this->transaction(5000)->id)
            ->call('toggleDue', $chosen->id)
            ->set('search', 'beta')
            ->assertSee('SCELTA-1')->assertSee('ALTRA-2')->assertDontSee('TERZA-3');
    }

    public function test_category_and_internal_transfer_can_be_corrected(): void
    {
        $category = ExpenseCategory::firstWhere('name', 'Auto');
        $transaction = $this->transaction(-5000);
        $transfer = $this->transfer(5000);

        $form = Livewire::test(BankTransactionForm::class)->call('open', $transaction->id)
            ->set('expense_category_id', $category->id)->call('saveDetails')->assertHasNoErrors()
            ->call('linkTransfer', $transfer->id)->assertHasNoErrors()
            ->set('is_internal_transfer', true)->call('saveDetails')->assertHasErrors('form')
            ->call('unlinkTransfer');
        $this->assertSame($category->id, $transaction->refresh()->expense_category_id);

        $form->set('is_internal_transfer', true)->call('saveDetails')->assertHasNoErrors();
        $this->assertTrue($transaction->refresh()->is_internal_transfer);
        $this->assertNull($transaction->expense_category_id);
    }

    public function test_table_filters_by_match_state(): void
    {
        $due = $this->invoice(['direction' => Invoice::ISSUED])->dues->sole();
        app(\App\Services\Treasury\TransactionMatching::class)->match($this->transaction(100000, description: 'ABBINATO'), [$due->id => 100000]);
        $this->transaction(-100, description: 'LIBERO');
        $this->transaction(-200, description: 'GIRO', attributes: ['is_internal_transfer' => true]);

        $table = Livewire::test(BankTransactionsTable::class)->assertSee('ABBINATO')->assertSee('LIBERO')->assertSee('GIRO');
        $table->call('setFilter', 'match', 'open')->assertSee('LIBERO')->assertDontSee('ABBINATO')->assertDontSee('GIRO');
        $table->call('setFilter', 'match', 'matched')->assertSee('ABBINATO')->assertDontSee('LIBERO');
        $table->call('setFilter', 'match', 'internal')->assertSee('GIRO')->assertDontSee('LIBERO');
    }

    public function test_overview_counts_the_payments_that_would_be_lost(): void
    {
        $due = $this->invoice()->dues->sole();
        app(\App\Services\Treasury\TransactionMatching::class)->match($this->transaction(100000), [$due->id => 100000]);

        Livewire::test(BankAccountsOverview::class)->assertSee('1 pagamenti di fatture');
    }

    public function test_a_transfer_is_saved_and_completes_the_contact(): void
    {
        $contact = $this->contact('Fornitore Prova');

        Livewire::test(BankTransferForm::class)
            ->set('billing_contact_id', $contact->id)->assertSet('beneficiary_name', 'Fornitore Prova')
            ->set('iban', self::IBAN)->set('amount', '50')->set('description', 'Saldo 12')
            ->call('save')->assertHasNoErrors()->assertRedirect(route('tesoreria.bonifici'));

        $this->assertSame(self::IBAN, BankTransfer::sole()->iban);
        $this->assertSame(self::IBAN, $contact->refresh()->iban);
    }

    public function test_a_changed_iban_needs_an_explicit_confirmation(): void
    {
        $contact = $this->contact('Fornitore Prova', ['iban' => self::IBAN]);

        $form = fn () => Livewire::test(BankTransferForm::class)
            ->set('billing_contact_id', $contact->id)->set('iban', self::OTHER_IBAN)->set('amount', '50')
            ->assertSee('ha un IBAN diverso');

        $form()->call('save')->assertHasNoErrors();
        $this->assertSame(self::IBAN, $contact->refresh()->iban);

        $form()->assertSee('Esiste già un bonifico uguale')->set('update_contact_iban', true)->call('save')->assertHasNoErrors();
        $this->assertSame(self::OTHER_IBAN, $contact->refresh()->iban);
    }

    public function test_our_own_iban_is_never_saved_on_a_contact(): void
    {
        $this->account('Conto Prova', ['iban' => self::IBAN]);
        $contact = $this->contact('Fornitore Prova');

        Livewire::test(BankTransferForm::class)
            ->set('billing_contact_id', $contact->id)->set('iban', self::IBAN)->set('amount', '50')
            ->assertSee('IBAN di un tuo conto')->call('save')->assertHasNoErrors();

        $this->assertNull($contact->refresh()->iban);
    }

    public function test_changing_the_amount_of_a_transfer_unlinks_its_movement(): void
    {
        $transaction = $this->transaction(-5000);
        $transfer = $this->transfer(5000, attributes: ['bank_transaction_id' => $transaction->id]);

        Livewire::test(BankTransferForm::class, ['transfer' => $transfer])->set('description', 'x')->call('save')->assertHasNoErrors();
        $this->assertSame($transaction->id, $transfer->refresh()->bank_transaction_id);

        Livewire::test(BankTransferForm::class, ['transfer' => $transfer])->set('amount', '60')->call('save')->assertHasNoErrors();
        $this->assertNull($transfer->refresh()->bank_transaction_id);
    }

    public function test_accounts_are_managed_from_the_settings(): void
    {
        $manager = Livewire::test(BankAccountsManager::class)->call('create')
            ->set('name', 'Conto A')->set('iban', self::IBAN)->set('manual_balance', '10')
            ->call('save')->assertHasErrors('manual_balance_on')
            ->set('manual_balance_on', '2026-12-01')->call('save')->assertHasNoErrors();

        $manager->call('create')->set('name', 'Conto A')->set('iban', self::IBAN)->call('save')->assertHasErrors(['name', 'iban']);

        $manager->call('resetForm');
        $account = BankAccount::sole();
        $statement = $this->statement($account);
        $manager->call('delete', $account->id)->assertHasErrors('delete');
        $statement->delete();
        $manager->call('delete', $account->id)->assertHasNoErrors();
        $this->assertModelMissing($account);
    }

    public function test_categories_and_rules_are_managed_from_the_settings(): void
    {
        $transaction = $this->transaction(-100, description: 'ENERGIA ELETTRICA CARTA');
        $manager = Livewire::test(ExpenseCategoriesManager::class)
            ->set('new_category', 'Utenze')->call('addCategory')->assertHasNoErrors()
            ->set('new_category', 'Utenze')->call('addCategory')->assertHasErrors('new_category');
        $category = ExpenseCategory::firstWhere('name', 'Utenze');

        $manager->set('rule_text', 'EN')->set('rule_category_id', $category->id)->call('addRule')->assertHasErrors('rule_text')
            ->set('rule_text', 'ENERGIA')->call('addRule')->assertHasNoErrors();

        // La regola nuova è l'ultima: "CARTA" vince finché non la si porta su
        $rule = ExpenseCategoryRule::firstWhere('contains', 'ENERGIA');
        foreach (range(1, ExpenseCategoryRule::count()) as $step) {
            $manager->call('moveRuleUp', $rule->id);
        }
        $this->assertSame(1, $rule->refresh()->position);

        $manager->call('applyRules');
        $this->assertSame($category->id, $transaction->refresh()->expense_category_id);

        $manager->call('toggle', $category->id, 'is_fixed_cost')->call('toggle', $category->id, 'is_investment');
        $this->assertSame([false, true], [$category->refresh()->is_fixed_cost, $category->is_investment]);

        $manager->call('deleteCategory', $category->id);
        $this->assertNull($transaction->refresh()->expense_category_id);
        $this->assertModelMissing($rule);
    }

    private function upload(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('conto.csv', $content);
    }
}

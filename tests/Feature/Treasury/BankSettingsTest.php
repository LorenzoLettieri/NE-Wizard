<?php

namespace Tests\Feature\Treasury;

use App\Livewire\BankAccountsManager;
use App\Livewire\ExpenseCategoriesManager;
use App\Models\BankAccount;
use App\Models\ExpenseCategory;
use App\Models\ExpenseCategoryRule;
use Livewire\Livewire;
use Tests\Feature\Billing\BillingTestCase;

/** Pagina "Conti e tipi di spesa" */
class BankSettingsTest extends BillingTestCase
{
    use BuildsTreasury;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAs($this->admin());
    }

    public function test_accounts_are_managed_from_the_settings(): void
    {
        $manager = Livewire::test(BankAccountsManager::class)->call('create')
            ->set('name', 'Conto A')->set('iban', 'IT60X0542811101000000123457')->call('save')->assertHasErrors('iban')
            ->set('iban', self::IBAN)->call('save')->assertHasNoErrors();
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
}

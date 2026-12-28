<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\ExpenseCategory;
use App\Models\ExpenseCategoryRule;
use App\Models\User;
use App\Services\Treasury\ExpenseCategorizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Livewire\Component;

/**
 * Categorie di spesa e regole che le assegnano, nelle impostazioni.
 */
class ExpenseCategoriesManager extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation;

    public $new_category;

    public $rule_text;

    public $rule_category_id;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditTreasury();
    }

    public function addCategory(): void
    {
        $this->validate(
            ['new_category' => ['required', 'string', 'max:100', Rule::unique('expense_categories', 'name')]],
            attributes: ['new_category' => 'categoria'],
        );
        ExpenseCategory::create(['name' => $this->new_category]);
        $this->new_category = null;
    }

    public function toggle(int $id, string $flag): void
    {
        abort_unless(in_array($flag, ['is_fixed_cost', 'is_investment'], true), 404);

        $category = ExpenseCategory::findOrFail($id);
        $value = ! $category->{$flag};
        // Un investimento non è un costo, quindi nemmeno un costo fisso
        $category->update([$flag => $value] + ($value ? ['is_fixed_cost' => false, 'is_investment' => false] : []));
    }

    public function deleteCategory(int $id): void
    {
        ExpenseCategory::findOrFail($id)->delete();
    }

    public function addRule(): void
    {
        $this->validate([
            'rule_text' => ['required', 'string', 'min:3', 'max:100'],
            'rule_category_id' => ['required', 'integer', 'exists:expense_categories,id'],
        ], ['rule_text.min' => 'Scrivi almeno 3 caratteri: un testo più corto si troverebbe ovunque.'] + $this->messages(), [
            'rule_text' => 'testo',
            'rule_category_id' => 'categoria',
        ]);

        ExpenseCategoryRule::create([
            'contains' => trim($this->rule_text),
            'expense_category_id' => $this->rule_category_id,
            'position' => (int) ExpenseCategoryRule::max('position') + 1,
        ]);
        $this->reset(['rule_text', 'rule_category_id']);
    }

    /** Vale la prima regola che corrisponde: l'ordine conta */
    public function moveRuleUp(int $id): void
    {
        DB::transaction(function () use ($id): void {
            $rules = ExpenseCategoryRule::query()->orderBy('position')->orderBy('id')->lockForUpdate()->get()->values();
            $index = $rules->search(fn (ExpenseCategoryRule $rule) => $rule->id === $id);

            if ($index === false || $index === 0) {
                return;
            }

            $order = $rules->all();
            [$order[$index - 1], $order[$index]] = [$order[$index], $order[$index - 1]];

            foreach ($order as $position => $rule) {
                $rule->update(['position' => $position + 1]);
            }
        });
    }

    public function deleteRule(int $id): void
    {
        ExpenseCategoryRule::findOrFail($id)->delete();
    }

    public function applyRules(ExpenseCategorizer $categorizer): void
    {
        $updated = $categorizer->categorizeMissing();
        $this->dispatch('notify', message: match ($updated) {
            0 => 'Nessuna uscita senza categoria corrisponde alle regole.',
            1 => '1 uscita ha ora una categoria.',
            default => "{$updated} uscite hanno ora una categoria.",
        }, type: 'success');
    }

    public function render()
    {
        return view('livewire.expense-categories-manager', [
            'categories' => ExpenseCategory::query()->withCount('transactions')->orderBy('name')->get(),
            'rules' => ExpenseCategoryRule::query()->with('category')->orderBy('position')->orderBy('id')->get(),
        ]);
    }
}

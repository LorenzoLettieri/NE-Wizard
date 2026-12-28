<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\PlannedExpense;
use App\Models\User;
use App\Support\Billing\BillingClock;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Spese presunte, una tantum, ancora da pagare.
 */
#[On('recurring-expenses-changed')]
class PlannedExpensesManager extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation;

    #[Locked]
    public ?int $expenseId = null;

    public bool $isEditing = false;

    public $description;

    public $amount;

    public $planned_on;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditTreasury();
    }

    public function create(): void
    {
        $this->resetForm();
        $this->planned_on = BillingClock::today()->toDateString();
        $this->isEditing = true;
    }

    public function edit(int $id): void
    {
        $expense = PlannedExpense::findOrFail($id);
        $this->resetForm();
        $this->expenseId = $expense->id;
        $this->fill($expense->only(['description', 'amount']));
        $this->planned_on = $expense->planned_on->toDateString();
        $this->isEditing = true;
    }

    public function save(): void
    {
        $data = $this->validate([
            'description' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'planned_on' => ['required', 'date_format:Y-m-d'],
        ], attributes: ['description' => 'descrizione', 'amount' => 'importo', 'planned_on' => 'data']);

        PlannedExpense::query()->findOrNew($this->expenseId)->fill($data)->save();
        $this->resetForm();
        $this->saved('Spesa salvata.');
    }

    public function toggle(int $id): void
    {
        $expense = PlannedExpense::findOrFail($id);
        $expense->update(['is_counted' => ! $expense->is_counted]);
        $this->saved($expense->is_counted ? 'Spesa contata nella previsione.' : 'Spesa esclusa dalla previsione.');
    }

    public function delete(int $id): void
    {
        PlannedExpense::findOrFail($id)->delete();
        $this->saved('Spesa eliminata.');
    }

    public function resetForm(): void
    {
        $this->resetValidation();
        $this->reset(['expenseId', 'isEditing', 'description', 'amount', 'planned_on']);
    }

    private function saved(string $message): void
    {
        $this->dispatch('cash-forecast-changed');
        $this->dispatch('notify', message: $message, type: 'success');
    }

    public function render()
    {
        return view('livewire.planned-expenses-manager', [
            'expenses' => PlannedExpense::query()->pending()->orderBy('planned_on')->orderBy('id')->get(),
        ]);
    }
}

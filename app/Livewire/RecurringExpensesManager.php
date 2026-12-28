<?php

namespace App\Livewire;

use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\RecurringExpense;
use App\Models\User;
use App\Support\Billing\BillingClock;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Elenco delle voci che tornano ogni mese.
 */
#[On('recurring-expenses-changed')]
class RecurringExpensesManager extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation;

    #[Locked]
    public ?int $expenseId = null;

    public bool $isEditing = false;

    public $name;

    public $amount;

    public $day_of_month;

    /** Mesi scritti come Y-m */
    public $active_from;

    public $active_until;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditTreasury();
    }

    public function create(): void
    {
        $this->resetForm();
        $this->active_from = BillingClock::today()->format('Y-m');
        $this->isEditing = true;
    }

    public function edit(int $id): void
    {
        $expense = RecurringExpense::findOrFail($id);
        $this->resetForm();
        $this->expenseId = $expense->id;
        $this->fill($expense->only(['name', 'amount', 'day_of_month']));
        $this->active_from = $expense->active_from->format('Y-m');
        $this->active_until = $expense->active_until?->format('Y-m');
        $this->isEditing = true;
    }

    public function save(): void
    {
        $this->active_until = $this->active_until ?: null;
        $data = $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'decimal:0,2', 'min:0.01', 'max:9999999999.99'],
            'day_of_month' => ['required', 'integer', 'min:1', 'max:31'],
            'active_from' => ['required', 'date_format:Y-m'],
            'active_until' => ['nullable', 'date_format:Y-m', 'after_or_equal:active_from'],
        ], ['after_or_equal' => 'L\'ultimo mese viene prima del primo.'] + $this->messages(), [
            'name' => 'nome',
            'amount' => 'importo',
            'day_of_month' => 'giorno',
            'active_from' => 'primo mese',
            'active_until' => 'ultimo mese',
        ]);

        RecurringExpense::query()->findOrNew($this->expenseId)->fill([
            'active_from' => $data['active_from'].'-01',
            'active_until' => $data['active_until'] === null ? null : $data['active_until'].'-01',
        ] + $data)->save();

        $this->resetForm();
        $this->dispatch('cash-forecast-changed');
        $this->dispatch('notify', message: 'Voce salvata.', type: 'success');
    }

    public function delete(int $id): void
    {
        RecurringExpense::findOrFail($id)->delete();
        $this->dispatch('cash-forecast-changed');
        $this->dispatch('notify', message: 'Voce eliminata.', type: 'success');
    }

    public function resetForm(): void
    {
        $this->resetValidation();
        $this->reset(['expenseId', 'isEditing', 'name', 'amount', 'day_of_month', 'active_from', 'active_until']);
    }

    public function render()
    {
        return view('livewire.recurring-expenses-manager', [
            'expenses' => RecurringExpense::query()->orderBy('day_of_month')->orderBy('name')->get(),
            'month' => BillingClock::today()->startOfMonth(),
        ]);
    }
}

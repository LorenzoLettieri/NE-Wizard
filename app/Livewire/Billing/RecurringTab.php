<?php

namespace App\Livewire\Billing;

use App\Domain\Billing\Cents;
use App\Livewire\Concerns\ChoosesForecastMonth;
use App\Models\RecurringExpense;
use App\Support\Billing\BillingTab;
use Livewire\Attributes\Locked;

/**
 * Scheda "Voci ricorrenti": le spese di ogni mese, che si modificano direttamente nella tabella.
 */
class RecurringTab extends Tab
{
    use ChoosesForecastMonth;

    /** Voce appena aggiunta, in cui mettere il cursore */
    #[Locked]
    public ?int $newId = null;

    #[Locked]
    public ?int $deletingId = null;

    protected function tab(): BillingTab
    {
        return BillingTab::Recurring;
    }

    public function add(): void
    {
        $this->authorize('create', RecurringExpense::class);
        $this->newId = RecurringExpense::create(['name' => ''])->id;
    }

    public function rename(int $id, string $name): void
    {
        $this->expense($id)->update(['name' => mb_substr(trim($name), 0, 255)]);
        $this->confirmSaved($id);
    }

    public function setAmount(int $id, string $amount): void
    {
        $expense = $this->expense($id);
        $cents = Cents::typed($amount);
        $isValid = $cents !== null && $cents >= 0;

        $expense->update(['amount' => $isValid ? Cents::toDecimal($cents) : null]);

        if ($isValid || trim($amount) === '') {
            $this->notice = null;
            $this->confirmSaved($id);
        } else {
            $this->complain("{$expense->label()}: l'importo non è un numero valido, per ora non è contato.");
        }
    }

    public function setDay(int $id, string $day): void
    {
        $day = (int) $day;
        $this->expense($id)->update(['day_of_month' => $day > 0 ? min($day, 31) : null]);
        $this->confirmSaved($id);
    }

    /** Vale anche per i mesi dopo, finché non si cambia di nuovo */
    public function setActive(int $id, bool $isActive): void
    {
        $this->expense($id)->setMonth($this->chosenMonth(), ['is_active' => $isActive]);
        $this->confirmSaved($id);
    }

    public function setPaid(int $id, bool $isPaid): void
    {
        $this->expense($id)->setMonth($this->chosenMonth(), ['paid' => $isPaid]);
        $this->confirmSaved($id);
    }

    public function askDelete(int $id): void
    {
        $this->deletingId = $this->expense($id)->id;
    }

    public function cancelDelete(): void
    {
        $this->deletingId = null;
    }

    public function delete(): void
    {
        if ($this->deletingId !== null) {
            $expense = $this->expense($this->deletingId);
            $this->authorize('delete', $expense);
            $expense->delete();
            $this->reset(['deletingId', 'notice']);
        }
    }

    /** Mostra per un attimo "Salvato" accanto alla voce */
    private function confirmSaved(int $id): void
    {
        $this->dispatch('expense-saved', id: $id);
    }

    private function expense(int $id): RecurringExpense
    {
        $expense = RecurringExpense::findOrFail($id);
        $this->authorize('update', $expense);

        return $expense;
    }

    public function render()
    {
        $month = $this->chosenMonth();
        $expenses = RecurringExpense::query()->with('months')->orderBy('id')->get();
        $active = $expenses->filter(fn (RecurringExpense $expense) => $expense->isActiveIn($month));
        $paid = $active->filter(fn (RecurringExpense $expense) => $expense->isPaidIn($month));
        $sum = fn ($expenses): string => Cents::format($expenses->sum(fn (RecurringExpense $expense) => $expense->cents()));

        return view('livewire.billing.recurring-tab', [
            'chosen' => $month,
            'monthOptions' => $this->monthOptions(),
            'expenses' => $expenses,
            'summary' => "Attive {$active->count()} su {$expenses->count()}: {$sum($active)}".($paid->isNotEmpty() ? ", di cui già pagati {$sum($paid)}" : ''),
            'canEdit' => $this->user()->canEditTreasury(),
            'deleting' => $this->deletingId === null ? null : RecurringExpense::find($this->deletingId),
        ]);
    }
}

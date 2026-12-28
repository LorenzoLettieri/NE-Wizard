<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\ExpenseCategory;
use App\Models\InvoiceDue;
use App\Models\InvoicePayment;
use App\Models\PlannedExpense;
use App\Models\RecurringExpense;
use App\Models\User;
use App\Services\Billing\BillingException;
use App\Services\Treasury\TransactionMatching;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Finestra di un movimento: fatture abbinate, bonifico e spesa prevista collegati, categoria e giro tra conti propri.
 */
class BankTransactionForm extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation;

    private const MAX_DUES = 30;

    #[Locked]
    public ?int $transactionId = null;

    public string $search = '';

    /** @var array<int, string>  id della rata => importo scritto */
    public array $amounts = [];

    public $expense_category_id;

    public $is_internal_transfer = false;

    /** Spesa prevista scelta: "r<id>" per una voce ricorrente, "p<id>" per una spesa presunta */
    public $expense_key = '';

    /** Mese pagato, per le voci ricorrenti: lo stipendio di dicembre può uscire a gennaio */
    public $expense_month;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditTreasury();
    }

    #[On('manage-bank-transaction')]
    public function open(int $id): void
    {
        $this->transactionId = BankTransaction::findOrFail($id)->id;
        $this->search = '';
        $this->resetForm();
    }

    /** Seleziona o toglie una rata. L'importo proposto è il residuo, o quanto resta del movimento */
    public function toggleDue(int $dueId): void
    {
        if (isset($this->amounts[$dueId])) {
            unset($this->amounts[$dueId]);

            return;
        }

        $chosen = array_sum(array_map(fn (?string $amount) => Cents::tryFrom($amount) ?? 0, $this->amounts));
        $available = max($this->transaction()->unmatchedCents() - $chosen, 0);
        $this->amounts[$dueId] = Cents::toDecimal(min(InvoiceDue::findOrFail($dueId)->residualCents(), $available));
    }

    public function match(TransactionMatching $matching): void
    {
        $this->validate(['amounts' => ['array', 'max:100'], 'amounts.*' => ['required', 'decimal:0,2', 'min:0.01']]);

        $this->attempt(fn () => $matching->match(
            $this->transaction(),
            array_map(fn (string $amount) => Cents::from($amount), $this->amounts),
            auth()->user(),
        ), 'Movimento abbinato.');
    }

    public function removePayment(int $id): void
    {
        $this->attempt(fn () => $this->transaction()->payments()->where('source', InvoicePayment::SOURCE_BANK)->findOrFail($id)->delete(), 'Abbinamento annullato.');
    }

    public function linkTransfer(int $id, TransactionMatching $matching): void
    {
        $this->attempt(fn () => $matching->linkTransfer(BankTransfer::query()->pending()->findOrFail($id), $this->transaction()), 'Bonifico collegato.');
    }

    public function unlinkTransfer(): void
    {
        $this->attempt(fn () => $this->transaction()->transfer?->update(['bank_transaction_id' => null]), 'Bonifico scollegato.');
    }

    public function linkExpense(TransactionMatching $matching): void
    {
        $this->validate([
            'expense_key' => ['required', 'regex:/^[rp]\d+$/'],
            'expense_month' => ['required', 'date_format:Y-m'],
        ]);

        $id = (int) substr($this->expense_key, 1);

        $this->attempt(fn () => $this->expense_key[0] === 'r'
            ? $matching->linkRecurring(RecurringExpense::findOrFail($id), CarbonImmutable::parse($this->expense_month.'-01'), $this->transaction())
            : $matching->linkPlanned(PlannedExpense::findOrFail($id), $this->transaction()), 'Spesa collegata.');
    }

    public function unlinkExpense(TransactionMatching $matching): void
    {
        $this->attempt(fn () => $matching->unlinkExpense($this->transaction()), 'Spesa scollegata.');
    }

    public function saveDetails(): void
    {
        $this->expense_category_id = $this->expense_category_id ?: null;
        $this->validate([
            'expense_category_id' => ['nullable', 'integer', 'exists:expense_categories,id'],
            'is_internal_transfer' => ['boolean'],
        ]);

        $this->attempt(function (): void {
            $transaction = $this->transaction();

            if ($this->is_internal_transfer && ($transaction->payments->isNotEmpty() || $transaction->transfer || $transaction->isExpectedExpense())) {
                throw new BillingException('Il movimento è abbinato: annulla prima gli abbinamenti.');
            }

            $transaction->update([
                'is_internal_transfer' => (bool) $this->is_internal_transfer,
                // Entrate e giri non hanno una categoria di spesa
                'expense_category_id' => $this->is_internal_transfer || $transaction->isIncoming() ? null : $this->expense_category_id,
            ]);
        }, 'Movimento aggiornato.');
    }

    protected function validationAttributes(): array
    {
        return ['amounts.*' => 'importo', 'expense_category_id' => 'categoria', 'expense_key' => 'spesa', 'expense_month' => 'mese'];
    }

    private function attempt(callable $action, string $message): void
    {
        try {
            $action();
        } catch (BillingException $exception) {
            $this->addError('form', $exception->getMessage());

            return;
        }

        $this->resetForm();
        $this->dispatch('bank-transactions-changed');
        $this->dispatch('notify', message: $message, type: 'success');
    }

    private function resetForm(): void
    {
        $this->resetValidation();
        $transaction = $this->transaction();
        $this->amounts = [];
        $this->expense_key = '';
        $this->expense_month = $transaction->booked_on->format('Y-m');
        $this->expense_category_id = $transaction->expense_category_id;
        $this->is_internal_transfer = $transaction->is_internal_transfer;
    }

    private function transaction(): BankTransaction
    {
        return BankTransaction::with(['account', ...BankTransaction::LINKS])->findOrFail($this->transactionId);
    }

    /** Rate da proporre: prima quelle citate nella causale, poi quelle con lo stesso importo, poi le più vicine */
    private function dues(BankTransaction $transaction): Collection
    {
        if ($transaction->is_internal_transfer || $transaction->isExpectedExpense() || $transaction->unmatchedCents() === 0) {
            return collect();
        }

        $cited = app(TransactionMatching::class)->citedDueIds($transaction);
        $chosen = array_keys($this->amounts);
        $search = trim($this->search);

        $query = InvoiceDue::query()->open()
            ->with(['invoice', 'payments'])
            ->whereHas('invoice', fn (Builder $invoice) => $invoice->where('direction', $transaction->invoiceDirection()));

        if ($search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn (Builder $filter) => $filter
                ->whereIn('invoice_dues.id', $chosen)
                ->orWhereHas('invoice', fn (Builder $invoice) => $invoice->where(fn (Builder $match) => $match
                    ->where('number', 'like', $like)
                    ->orWhere('counterparty_name', 'like', $like))));
        }

        return $query->orderByRaw('due_on is null')->orderBy('due_on')->orderBy('id')->get()
            ->sortBy(fn (InvoiceDue $due) => match (true) {
                in_array($due->id, $chosen, true) => 0,
                in_array($due->id, $cited, true) => 1,
                $due->residualCents() === $transaction->unmatchedCents() => 2,
                default => 3,
            })
            ->values()
            ->map(fn (InvoiceDue $due) => ['due' => $due, 'isCited' => in_array($due->id, $cited, true)]);
    }

    /** @return array<string, string> */
    private function expenseOptions(?BankTransaction $transaction): array
    {
        if ($transaction === null || $transaction->isIncoming() || $transaction->is_internal_transfer || $transaction->isExpectedExpense() || $transaction->payments->isNotEmpty()) {
            return [];
        }

        return RecurringExpense::query()->orderBy('name')->get()
            ->mapWithKeys(fn (RecurringExpense $expense) => ["r{$expense->id}" => "{$expense->name}, ogni mese ".Cents::format($expense->cents())])
            ->merge(PlannedExpense::query()->pending()->orderBy('planned_on')->get()
                ->mapWithKeys(fn (PlannedExpense $expense) => ["p{$expense->id}" => "{$expense->description}, {$expense->planned_on->format('d/m/Y')}, ".Cents::format($expense->cents())]))
            ->all();
    }

    public function render()
    {
        $transaction = $this->transactionId === null ? null
            : BankTransaction::with(['account', ...BankTransaction::LINKS])->find($this->transactionId);
        $dues = $transaction === null ? collect() : $this->dues($transaction);

        return view('livewire.bank-transaction-form', [
            'transaction' => $transaction,
            'dues' => $dues->take(self::MAX_DUES),
            'hiddenDues' => max($dues->count() - self::MAX_DUES, 0),
            'chosenCents' => array_sum(array_map(fn (mixed $amount) => Cents::tryFrom($amount) ?? 0, $this->amounts)),
            'expenses' => $this->expenseOptions($transaction),
            'categories' => ExpenseCategory::query()->orderBy('name')->pluck('name', 'id'),
            'transfers' => $transaction === null || $transaction->isIncoming() || $transaction->transfer || $transaction->is_internal_transfer
                ? collect()
                : BankTransfer::query()->pending()->where('amount', Cents::toDecimal(-$transaction->cents()))->orderByDesc('ordered_on')->limit(10)->get(),
        ]);
    }
}

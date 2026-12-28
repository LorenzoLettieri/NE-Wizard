<?php

namespace App\Livewire;

use App\Domain\Billing\Cents;
use App\Livewire\Concerns\AuthorizesComponentAccess;
use App\Livewire\Concerns\HasItalianValidation;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\User;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoicePayments;
use App\Support\Billing\BillingClock;
use Carbon\CarbonImmutable;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Finestra di una rata: incassi registrati, nuovo incasso anche parziale, note di credito e data prevista.
 */
class InvoicePaymentForm extends Component
{
    use AuthorizesComponentAccess;
    use HasItalianValidation;

    #[Locked]
    public ?int $dueId = null;

    public $amount;

    public $paid_on;

    public $expected_on;

    public $credit_note_id;

    protected function canAccessComponent(User $user): bool
    {
        return $user->canEditInvoices();
    }

    #[On('manage-due')]
    public function open(int $id): void
    {
        $this->dueId = InvoiceDue::findOrFail($id)->id;
        $this->resetForm();
    }

    public function savePayment(InvoicePayments $payments): void
    {
        $this->validate([
            'amount' => ['required', 'decimal:0,2', 'min:0.01'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.BillingClock::today()->toDateString()],
        ]);

        $this->attempt(fn () => $payments->record(
            $this->due(),
            Cents::from($this->amount),
            CarbonImmutable::parse($this->paid_on),
            auth()->user(),
        ), 'amount', 'Pagamento registrato.');
    }

    public function applyCreditNote(InvoicePayments $payments): void
    {
        $this->validate(['credit_note_id' => ['required', 'integer', 'exists:invoices,id']]);

        $this->attempt(function () use ($payments): void {
            $due = $this->due();
            $note = Invoice::findOrFail($this->credit_note_id);
            $payments->applyCreditNote($due, $note, min($due->residualCents(), $note->unappliedCreditCents()), auth()->user());
        }, 'credit_note_id', 'Nota di credito applicata.');
    }

    public function removePayment(int $id, InvoicePayments $payments): void
    {
        $this->attempt(fn () => $payments->remove($this->due()->payments()->findOrFail($id)), 'payments', 'Pagamento annullato.');
    }

    public function saveExpectedDate(): void
    {
        $this->validate(['expected_on' => ['nullable', 'date_format:Y-m-d']]);

        $this->attempt(fn () => $this->due()->update(['expected_on' => $this->expected_on ?: null]), 'expected_on', 'Data prevista salvata.');
    }

    protected function validationAttributes(): array
    {
        return [
            'amount' => 'importo',
            'paid_on' => 'data',
            'expected_on' => 'data prevista',
            'credit_note_id' => 'nota di credito',
        ];
    }

    private function attempt(callable $action, string $errorField, string $message): void
    {
        try {
            $action();
        } catch (BillingException $exception) {
            $this->addError($errorField, $exception->getMessage());

            return;
        }

        $this->resetForm();
        $this->dispatch('invoice-payments-changed');
        $this->dispatch('notify', message: $message, type: 'success');
    }

    private function resetForm(): void
    {
        $this->resetValidation();
        $due = $this->due();
        $this->amount = $due->residualCents() > 0 ? Cents::toDecimal($due->residualCents()) : null;
        $this->paid_on = BillingClock::today()->toDateString();
        $this->expected_on = $due->expected_on?->toDateString();
        $this->credit_note_id = null;
    }

    private function due(): InvoiceDue
    {
        return InvoiceDue::with(['invoice', 'payments.creditNote', 'payments.user'])->findOrFail($this->dueId);
    }

    public function render()
    {
        $due = $this->dueId === null ? null : InvoiceDue::with(['invoice', 'payments.creditNote', 'payments.user'])->find($this->dueId);

        return view('livewire.invoice-payment-form', [
            'due' => $due,
            'residual' => $due?->residualCents() ?? 0,
            'creditNotes' => $due === null ? collect() : Invoice::query()
                ->where('document_type', Invoice::CREDIT_NOTE_TYPE)
                ->where('direction', $due->invoice->direction)
                ->where('billing_contact_id', $due->invoice->billing_contact_id)
                ->with('creditApplications')
                ->orderByDesc('issued_on')
                ->get()
                ->filter(fn (Invoice $note) => $note->unappliedCreditCents() > 0),
        ]);
    }
}

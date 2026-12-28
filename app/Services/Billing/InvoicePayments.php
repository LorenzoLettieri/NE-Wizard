<?php

namespace App\Services\Billing;

use App\Domain\Billing\Cents;
use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Support\Billing\BillingClock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Registra e annulla gli incassi (o i pagamenti) delle rate.
 *
 * La rata resta bloccata durante la scrittura: due persone che incassano insieme la stessa rata
 * non possono superarne l'importo.
 */
final class InvoicePayments
{
    public function record(InvoiceDue $due, int $cents, CarbonImmutable $paidOn, ?User $user = null): InvoicePayment
    {
        if ($paidOn->gt(BillingClock::today())) {
            throw new BillingException('La data del pagamento non può essere nel futuro.');
        }

        return DB::transaction(fn () => $this->addToDue($due, $cents, [
            'paid_on' => $paidOn,
            'source' => InvoicePayment::SOURCE_MANUAL,
            'user_id' => $user?->id,
        ]));
    }

    /** Usa su una rata scelta dall'utente la parte ancora disponibile di una nota di credito */
    public function applyCreditNote(InvoiceDue $due, Invoice $note, int $cents, ?User $user = null): InvoicePayment
    {
        return DB::transaction(function () use ($due, $note, $cents, $user): InvoicePayment {
            $note = Invoice::query()->lockForUpdate()->findOrFail($note->getKey());
            $invoice = $due->invoice;

            if (! $note->isCreditNote() || $note->direction !== $invoice->direction || $note->billing_contact_id !== $invoice->billing_contact_id) {
                throw new BillingException('La nota di credito è di un altro contatto.');
            }

            if ($cents > $note->unappliedCreditCents()) {
                throw new BillingException(sprintf('Della nota di credito restano %s.', Cents::format($note->unappliedCreditCents())));
            }

            return $this->addToDue($due, $cents, [
                'paid_on' => $note->issued_on,
                'source' => InvoicePayment::SOURCE_CREDIT_NOTE,
                'credit_note_id' => $note->id,
                'user_id' => $user?->id,
            ]);
        });
    }

    /** Incasso (o pagamento) che risulta da un movimento bancario: la data è quella della banca */
    public function recordFromBank(InvoiceDue $due, int $cents, BankTransaction $transaction, ?User $user = null): InvoicePayment
    {
        if ($due->invoice->direction !== $transaction->invoiceDirection()) {
            throw new BillingException('Un\'entrata si abbina a una fattura emessa, un\'uscita a una ricevuta.');
        }

        return DB::transaction(fn () => $this->addToDue($due, $cents, [
            'paid_on' => $transaction->booked_on,
            'source' => InvoicePayment::SOURCE_BANK,
            'bank_transaction_id' => $transaction->id,
            'user_id' => $user?->id,
        ]));
    }

    public function remove(InvoicePayment $payment): void
    {
        if (! in_array($payment->source, [InvoicePayment::SOURCE_MANUAL, InvoicePayment::SOURCE_CREDIT_NOTE], true)) {
            throw new BillingException('Questo pagamento viene da un movimento bancario: si annulla dalla pagina dei movimenti.');
        }

        $payment->delete();
    }

    /** @param  array<string, mixed>  $attributes */
    private function addToDue(InvoiceDue $due, int $cents, array $attributes): InvoicePayment
    {
        if ($cents <= 0) {
            throw new BillingException('L\'importo deve essere maggiore di zero.');
        }

        $locked = InvoiceDue::query()->lockForUpdate()->findOrFail($due->getKey());
        $residual = $locked->residualCents();

        if ($cents > $residual) {
            throw new BillingException(sprintf('L\'importo supera il residuo della rata (%s).', Cents::format($residual)));
        }

        return $locked->payments()->create(['amount' => Cents::toDecimal($cents)] + $attributes);
    }
}

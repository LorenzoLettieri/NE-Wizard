<?php

namespace App\Services\Billing;

use App\Domain\Billing\Cents;
use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\InvoicePayment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Segna le fatture come incassate o da incassare. Un incasso copre sempre tutto ciò che resta della rata.
 */
final class InvoicePayments
{
    /** Incasso segnato a mano: la data del bonifico non si conosce */
    public function collect(InvoiceDue $due, ?User $user = null): void
    {
        $this->settle($due, ['paid_on' => null, 'source' => InvoicePayment::SOURCE_MANUAL, 'user_id' => $user?->id]);
    }

    /** Incasso che risulta da un movimento bancario: la data è quella della banca */
    public function collectFromBank(InvoiceDue $due, BankTransaction $transaction, ?User $user = null): void
    {
        if ($due->invoice->direction !== Invoice::ISSUED || ! $transaction->isIncoming()) {
            throw new BillingException('Un\'entrata si collega solo a una fattura emessa.');
        }

        $this->settle($due, [
            'paid_on' => $transaction->booked_on,
            'source' => InvoicePayment::SOURCE_BANK,
            'bank_transaction_id' => $transaction->id,
            'user_id' => $user?->id,
        ]);
    }

    /** La fattura torna da incassare. Le note di credito restano: riducono l'importo, non sono incassi */
    public function reopen(InvoiceDue $due): void
    {
        $due->payments()->where('source', '!=', InvoicePayment::SOURCE_CREDIT_NOTE)->delete();
        $due->unsetRelation('payments');
    }

    /** @param  array<string, mixed>  $attributes */
    private function settle(InvoiceDue $due, array $attributes): void
    {
        DB::transaction(function () use ($due, $attributes): void {
            // La rata resta bloccata: due persone che la incassano insieme non possono pagarla due volte
            $locked = InvoiceDue::query()->lockForUpdate()->findOrFail($due->getKey());
            $residual = $locked->residualCents();

            if ($residual === 0) {
                throw new BillingException("La fattura {$locked->invoice->number} risulta già incassata.");
            }

            $locked->payments()->create(['amount' => Cents::toDecimal($residual)] + $attributes);
        });

        $due->unsetRelation('payments');
    }
}

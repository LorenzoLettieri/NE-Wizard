<?php

namespace App\Services\Billing;

use App\Domain\Billing\Cents;
use App\Models\BankTransaction;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\InvoicePayment;
use App\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Segna le fatture come incassate o da incassare. Un incasso copre sempre tutto ciò che resta della rata.
 */
final class InvoicePayments
{
    /** Incasso segnato a mano: la data del bonifico non si conosce */
    public function collect(InvoiceDue $due, ?User $user = null): InvoicePayment
    {
        return $this->settle($due, ['paid_on' => null, 'source' => InvoicePayment::SOURCE_MANUAL, 'user_id' => $user?->id]);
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

    /**
     * La fattura torna da incassare. Le note di credito restano: riducono l'importo, non sono incassi.
     *
     * @return list<array<string, mixed>> incassi tolti, da passare a restore() per rimetterli
     */
    public function reopen(InvoiceDue $due): array
    {
        $removed = DB::transaction(function () use ($due): array {
            $payments = $due->payments()->where('source', '!=', InvoicePayment::SOURCE_CREDIT_NOTE)->get();
            InvoicePayment::query()->whereKey($payments->modelKeys())->delete();

            return $payments->map(fn (InvoicePayment $payment) => [
                ...$payment->only(['amount', 'source', 'bank_transaction_id', 'user_id']),
                'paid_on' => $payment->paid_on?->toDateString(),
                // Le altre fatture pagate dallo stesso bonifico: se cambiano, il bonifico è stato ricollegato
                'others' => self::paidBy($payment->bank_transaction_id),
            ])->values()->all();
        });

        $due->unsetRelation('payments');

        return $removed;
    }

    /** Annulla un incasso appena segnato a mano */
    public function cancel(InvoiceDue $due, int $paymentId): void
    {
        if ($due->payments()->whereKey($paymentId)->where('source', InvoicePayment::SOURCE_MANUAL)->delete() === 0) {
            throw self::changedMeanwhile();
        }

        $due->unsetRelation('payments');
    }

    /**
     * Rimette gli incassi tolti da reopen() com'erano, con la data e il movimento della banca.
     *
     * @param  list<array<string, mixed>>  $removed
     */
    public function restore(InvoiceDue $due, array $removed): void
    {
        DB::transaction(function () use ($due, $removed): void {
            $locked = InvoiceDue::query()->lockForUpdate()->findOrFail($due->getKey());

            if ($locked->residualCents() !== array_sum(array_map(fn (array $payment) => Cents::from($payment['amount']), $removed))) {
                throw self::changedMeanwhile();
            }

            foreach ($removed as $payment) {
                $transactionId = $payment['bank_transaction_id'];

                if ($transactionId !== null && (BankTransaction::query()->lockForUpdate()->find($transactionId) === null || self::paidBy($transactionId) !== $payment['others'])) {
                    throw self::changedMeanwhile();
                }

                $locked->payments()->create(Arr::except($payment, 'others'));
            }
        });

        $due->unsetRelation('payments');
    }

    /** @return list<int>  incassi che arrivano da un movimento */
    private static function paidBy(?int $transactionId): array
    {
        return $transactionId === null ? [] : InvoicePayment::query()->where('bank_transaction_id', $transactionId)->orderBy('id')->pluck('id')->all();
    }

    private static function changedMeanwhile(): BillingException
    {
        return new BillingException('Non si può più annullare: nel frattempo la fattura è cambiata.');
    }

    /** @param  array<string, mixed>  $attributes */
    private function settle(InvoiceDue $due, array $attributes): InvoicePayment
    {
        $payment = DB::transaction(function () use ($due, $attributes): InvoicePayment {
            // La rata resta bloccata: due persone che la incassano insieme non possono pagarla due volte
            $locked = InvoiceDue::query()->lockForUpdate()->findOrFail($due->getKey());
            $residual = $locked->residualCents();

            if ($residual === 0) {
                throw new BillingException("La fattura {$locked->invoice->number} risulta già incassata.");
            }

            return $locked->payments()->create(['amount' => Cents::toDecimal($residual)] + $attributes);
        });

        $due->unsetRelation('payments');

        return $payment;
    }
}

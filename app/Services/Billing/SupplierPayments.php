<?php

namespace App\Services\Billing;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\PartyName;
use App\Models\BankTransfer;
use App\Models\Invoice;
use Illuminate\Support\Collection;

/**
 * Trova il bonifico che paga ogni fattura ricevuta: quello indicato, oppure stesso nome e stesso importo.
 */
final class SupplierPayments
{
    /** @var Collection<string, Collection<int, BankTransfer>>  per importo, dal più vecchio */
    private readonly Collection $byAmount;

    /** @var Collection<int, BankTransfer> */
    private readonly Collection $byId;

    public function __construct()
    {
        $this->byId = BankTransfer::query()->with('transaction')->orderBy('ordered_on')->orderBy('id')->get()->toBase()->keyBy('id');
        $chosen = Invoice::query()->whereNotNull('bank_transfer_id')->pluck('bank_transfer_id')->all();
        $this->byAmount = $this->byId->except($chosen)->groupBy(fn (BankTransfer $transfer) => (string) $transfer->cents());
    }

    public function transferFor(Invoice $invoice): ?BankTransfer
    {
        if ($invoice->isCreditNote()) {
            return null;
        }

        if ($invoice->bank_transfer_id !== null) {
            return $this->byId->get($invoice->bank_transfer_id);
        }

        return $this->byAmount->get((string) Cents::from($invoice->payable_amount), collect())
            ->first(fn (BankTransfer $transfer) => $transfer->ordered_on->gte($invoice->issued_on)
                && ($transfer->billing_contact_id === $invoice->billing_contact_id || PartyName::same($transfer->beneficiary_name, $invoice->counterparty_name)));
    }

    /** Nessun bonifico trovato e qualcosa da pagare. Un bonifico ancora in attesa è già stato fatto */
    public function isUnpaid(Invoice $invoice): bool
    {
        return ! $invoice->isCreditNote() && Cents::from($invoice->payable_amount) > 0 && $this->transferFor($invoice) === null;
    }

    /** @return Collection<int, Collection<int, Invoice>>  id del bonifico => fatture pagate */
    public function invoicesByTransfer(): Collection
    {
        return Invoice::query()->where('direction', Invoice::RECEIVED)->invoicesOnly()->orderBy('issued_on')->get()->toBase()
            ->groupBy(fn (Invoice $invoice) => $this->transferFor($invoice)?->id ?? 0)
            ->forget(0);
    }
}

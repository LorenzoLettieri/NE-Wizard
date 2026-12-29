<?php

namespace App\Services\Billing;

use App\Domain\Billing\DueLine;
use App\Domain\Billing\InvoiceKey;
use App\Domain\Treasury\PartyName;
use App\Models\BankTransaction;
use App\Models\BillingContact;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Fatture emesse: ognuna ha una scadenza sola, che è incassata oppure no.
 */
final class IssuedInvoices
{
    public function __construct(private readonly InvoiceWriter $writer, private readonly InvoicePayments $payments) {}

    /** Se la stessa fattura era già stata aggiunta a mano in "Scadenze fatture" ne prende il posto */
    public function create(InvoiceData $data, ?User $user = null, bool $isCollected = false): Invoice
    {
        return DB::transaction(function () use ($data, $user, $isCollected): Invoice {
            $scheduled = $data->source === Invoice::SOURCE_SCHEDULE || $data->isCreditNote() ? null : $this->scheduledFor($data);
            $transaction = null;

            if ($scheduled !== null) {
                $due = $scheduled->dues->first();
                $transaction = $this->bankTransaction($due);
                $isCollected = $isCollected || $due?->isCollected() === true;
                $this->writer->delete($scheduled);
            }

            return $this->settle($this->writer->create($data), $isCollected, $transaction, $user);
        });
    }

    public function update(Invoice $invoice, InvoiceData $data, bool $isCollected, ?User $user = null): Invoice
    {
        return DB::transaction(function () use ($invoice, $data, $isCollected, $user): Invoice {
            $due = $invoice->dues()->with('payments')->first();
            $transaction = $this->bankTransaction($due);

            // L'incasso si rifà sul nuovo importo: una fattura incassata lo è sempre per intero
            if ($due !== null) {
                $this->payments->reopen($due);
            }

            return $this->settle($this->writer->update($invoice, $data), $isCollected, $transaction, $user);
        });
    }

    /** @return Collection<int, InvoiceDue>  ancora da incassare, senza note di credito */
    public function open(): Collection
    {
        return InvoiceDue::query()->whereHas('invoice', fn ($invoice) => $invoice->where('direction', Invoice::ISSUED)->invoicesOnly())->with(['invoice', 'payments'])->get()->toBase()
            ->filter(fn (InvoiceDue $due) => ! $due->isCollected() && $due->netCents() > 0)->values();
    }

    /** Con una scadenza nuova la data di incasso prevista a mano non vale più */
    public function changeTerm(InvoiceDue $due, ?CarbonImmutable $dueOn): void
    {
        $due->update(['due_on' => $dueOn, 'expected_on' => null]);
    }

    /** La rata unica di una fattura, con la data di incasso prevista se la scadenza non cambia */
    public static function due(?Invoice $invoice, int $cents, ?CarbonImmutable $dueOn): DueLine
    {
        $current = $invoice?->dues->first();
        $isSame = $current !== null && $current->due_on?->toDateString() === $dueOn?->toDateString();

        return new DueLine($cents, $dueOn, expectedOn: $isSame ? $current->expected_on : null, id: $current?->id);
    }

    /** Il contatto con quel nome, aggiunto in rubrica come cliente se manca */
    public static function client(string $name): BillingContact
    {
        return BillingContact::query()->orderBy('id')->get()->first(fn (BillingContact $contact) => PartyName::same($contact->name, $name))
            ?? BillingContact::create(['name' => $name, 'role' => 'cliente'])->refresh();
    }

    private function settle(Invoice $invoice, bool $isCollected, ?BankTransaction $transaction, ?User $user): Invoice
    {
        $due = $invoice->dues()->with(['payments', 'invoice'])->first();

        if (! $isCollected || $due === null || $due->residualCents() === 0) {
            return $invoice;
        }

        $transaction === null ? $this->payments->collect($due, $user) : $this->payments->collectFromBank($due, $transaction, $user);

        return $invoice->refresh();
    }

    private function bankTransaction(?InvoiceDue $due): ?BankTransaction
    {
        $id = $due?->payments->firstWhere('bank_transaction_id', '!=', null)?->bank_transaction_id;

        return $id === null ? null : BankTransaction::find($id);
    }

    private function scheduledFor(InvoiceData $data): ?Invoice
    {
        $name = BillingContact::findOrFail($data->contactId)->name;
        $number = InvoiceKey::normalizeNumber($data->number);

        return Invoice::query()->where('source', Invoice::SOURCE_SCHEDULE)
            ->whereBetween('issued_on', [$data->issuedOn->startOfYear()->toDateString(), $data->issuedOn->endOfYear()->toDateString()])
            ->with(['dues.payments', 'contact'])->orderBy('id')->get()
            ->first(fn (Invoice $invoice) => InvoiceKey::normalizeNumber($invoice->number) === $number
                && ($invoice->billing_contact_id === $data->contactId || PartyName::similar($invoice->contact->name, $name)));
    }
}

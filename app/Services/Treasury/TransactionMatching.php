<?php

namespace App\Services\Treasury;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\BankMovement;
use App\Domain\Treasury\InvoiceMatcher;
use App\Domain\Treasury\MatchProposal;
use App\Domain\Treasury\OpenDue;
use App\Domain\Treasury\PendingTransfer;
use App\Domain\Treasury\TransferMatcher;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoicePayments;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Collega i movimenti bancari alle rate delle fatture e ai bonifici. Propone soltanto: scrive quando l'utente conferma.
 */
final class TransactionMatching
{
    /** Le proposte riguardano i movimenti più recenti: più indietro si abbina a mano */
    private const PROPOSAL_MOVEMENTS = 1000;

    public function __construct(private readonly InvoicePayments $payments) {}

    /** @return array<int, MatchProposal>  per id del movimento */
    public function invoiceProposals(): array
    {
        $proposals = [];

        foreach ([Invoice::ISSUED, Invoice::RECEIVED] as $direction) {
            $dues = $this->openDues($direction);

            if ($dues === []) {
                continue;
            }

            $movements = $this->unmatched($direction)
                ->orderByDesc('booked_on')
                ->orderByDesc('id')
                ->limit(self::PROPOSAL_MOVEMENTS)
                ->get()
                ->map(fn (BankTransaction $transaction) => $this->movement($transaction))
                ->all();

            $proposals += InvoiceMatcher::propose(array_reverse($movements), $dues);
        }

        return $proposals;
    }

    /**
     * Rate citate nella causale, da preselezionare nell'abbinamento a mano.
     *
     * @return list<int>
     */
    public function citedDueIds(BankTransaction $transaction): array
    {
        $groups = InvoiceMatcher::citedDues($this->movement($transaction), $this->openDues($transaction->invoiceDirection()));

        return array_map(fn (OpenDue $due) => $due->id, array_merge(...array_values($groups)));
    }

    /**
     * Collega un movimento a una o più rate, anche per una parte dell'importo.
     *
     * @param  array<int, int>  $dues  id della rata => centesimi
     */
    public function match(BankTransaction $transaction, array $dues, ?User $user = null): void
    {
        DB::transaction(function () use ($transaction, $dues, $user): void {
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());

            if ($transaction->is_internal_transfer) {
                throw new BillingException('Un giro tra conti propri non si abbina a una fattura.');
            }

            if ($dues === []) {
                throw new BillingException('Scegli almeno una rata.');
            }

            if (array_sum($dues) > $transaction->unmatchedCents()) {
                throw new BillingException(sprintf('Gli importi superano la parte del movimento ancora da abbinare (%s).', Cents::format($transaction->unmatchedCents())));
            }

            // Sempre nello stesso ordine, così due abbinamenti contemporanei non si bloccano a vicenda
            ksort($dues);

            foreach ($dues as $dueId => $cents) {
                $this->payments->recordFromBank(InvoiceDue::with('invoice')->findOrFail($dueId), $cents, $transaction, $user);
            }
        });
    }

    /** Annulla gli abbinamenti con le fatture. Gli incassi registrati a mano non si toccano */
    public function unmatch(BankTransaction $transaction): void
    {
        $transaction->payments()->where('source', InvoicePayment::SOURCE_BANK)->delete();
    }

    /** @return array<int, int>  id del bonifico => id del movimento */
    public function transferProposals(): array
    {
        $transfers = BankTransfer::query()->pending()->orderBy('ordered_on')->get();

        if ($transfers->isEmpty()) {
            return [];
        }

        $movements = BankTransaction::query()->outgoing()
            ->whereDoesntHave('transfer')
            ->whereIn('amount', $transfers->map(fn (BankTransfer $transfer) => Cents::toDecimal(-$transfer->cents()))->unique()->all())
            ->where('booked_on', '>=', $transfers->min('ordered_on')->subDays(3)->toDateString())
            ->get();

        return TransferMatcher::propose(
            $transfers->map(fn (BankTransfer $transfer) => new PendingTransfer($transfer->id, $transfer->ordered_on, $transfer->cents(), $transfer->beneficiary_name))->all(),
            $movements->map(fn (BankTransaction $transaction) => new BankMovement($transaction->id, $transaction->booked_on, abs($transaction->cents()), $transaction->description))->all(),
        );
    }

    public function linkTransfer(BankTransfer $transfer, BankTransaction $transaction): void
    {
        DB::transaction(function () use ($transfer, $transaction): void {
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());

            if ($transaction->cents() !== -$transfer->cents()) {
                throw new BillingException('Bonifico e movimento hanno importi diversi.');
            }

            if ($transaction->transfer()->whereKeyNot($transfer->getKey())->exists()) {
                throw new BillingException('Questo movimento è già collegato a un altro bonifico.');
            }

            $transfer->update(['bank_transaction_id' => $transaction->id]);
        });
    }

    /** @return list<OpenDue> */
    private function openDues(string $direction): array
    {
        return InvoiceDue::query()->open()
            ->whereHas('invoice', fn (Builder $invoice) => $invoice->where('direction', $direction))
            ->with(['invoice', 'payments'])
            // Le rate più vicine per prime: tra rate uguali si salda la più vecchia
            ->orderByRaw('due_on is null')
            ->orderBy('due_on')
            ->orderBy('id')
            ->get()
            ->map(fn (InvoiceDue $due) => new OpenDue(
                id: $due->id,
                invoiceId: $due->invoice_id,
                number: $due->invoice->number,
                issuedOn: $due->invoice->issued_on,
                residualCents: $due->residualCents(),
                contactId: $due->invoice->billing_contact_id,
                contactName: $due->invoice->counterparty_name,
            ))
            ->all();
    }

    private function unmatched(string $direction): Builder
    {
        $query = $direction === Invoice::ISSUED ? BankTransaction::query()->incoming() : BankTransaction::query()->outgoing();

        return $query->with('transfer')->where('is_internal_transfer', false)->whereDoesntHave('payments');
    }

    /** La causale scritta sul bonifico cita spesso le fatture meglio della descrizione della banca */
    private function movement(BankTransaction $transaction): BankMovement
    {
        $transfer = $transaction->transfer;

        return new BankMovement(
            $transaction->id,
            $transaction->booked_on,
            abs($transaction->cents()),
            trim($transaction->description.' '.$transfer?->beneficiary_name.' '.$transfer?->description),
        );
    }
}

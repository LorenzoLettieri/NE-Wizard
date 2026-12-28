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
use App\Models\PlannedExpense;
use App\Models\RecurringExpense;
use App\Models\RecurringExpenseMonth;
use App\Models\User;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoicePayments;
use App\Support\Billing\BillingClock;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Collega i movimenti bancari alle rate delle fatture, ai bonifici e alle spese previste. Propone soltanto: scrive quando l'utente conferma.
 */
final class TransactionMatching
{
    /** Le proposte riguardano i movimenti più recenti: più indietro si abbina a mano */
    private const PROPOSAL_MOVEMENTS = 1000;

    /** Le spese previste si cercano solo tra le uscite recenti */
    private const EXPENSE_DAYS = 60;

    /** Distanza massima tra la data prevista di una spesa e il suo movimento */
    private const PLANNED_DAYS = 15;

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

            if ($transaction->isExpectedExpense()) {
                throw new BillingException('Il movimento è già collegato a una spesa prevista: scollegala prima.');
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

    /**
     * Uscite con lo stesso importo di una sola spesa prevista: una voce ricorrente non ancora pagata in quel mese
     * o una spesa presunta con una data vicina.
     *
     * @return array<int, array{recurring: ?RecurringExpense, planned: ?PlannedExpense, on: CarbonImmutable}>  per id del movimento
     */
    public function expenseProposals(): array
    {
        $recurring = RecurringExpense::query()->with('months')->get();
        $planned = PlannedExpense::query()->pending()->orderBy('planned_on')->get();

        if ($recurring->isEmpty() && $planned->isEmpty()) {
            return [];
        }

        $proposals = [];
        $used = [];
        $transactions = BankTransaction::query()->outgoing()->unlinked()
            ->where('booked_on', '>=', BillingClock::today()->subDays(self::EXPENSE_DAYS)->toDateString())
            ->orderBy('booked_on')->orderBy('id')->get();

        foreach ($transactions as $transaction) {
            $month = $transaction->booked_on->format('Y-m');
            $candidates = $recurring
                ->filter(fn (RecurringExpense $expense) => $expense->cents() === -$transaction->cents()
                    && $expense->isActiveIn($transaction->booked_on)
                    && ! isset($used["r{$expense->id}|{$month}"])
                    && ! $expense->months->contains(fn (RecurringExpenseMonth $state) => $state->month->format('Y-m') === $month && ($state->skipped || $state->isPaid())))
                ->map(fn (RecurringExpense $expense) => ["r{$expense->id}|{$month}", ['recurring' => $expense, 'planned' => null]])
                ->toBase()
                ->merge($planned
                    ->filter(fn (PlannedExpense $expense) => $expense->cents() === -$transaction->cents()
                        && ! isset($used["p{$expense->id}"])
                        && abs($expense->planned_on->diffInDays($transaction->booked_on)) <= self::PLANNED_DAYS)
                    ->map(fn (PlannedExpense $expense) => ["p{$expense->id}", ['recurring' => null, 'planned' => $expense]]));

            if ($candidates->count() === 1) {
                [$key, $proposal] = $candidates->first();
                $used[$key] = true;
                $proposals[$transaction->id] = $proposal + ['on' => $transaction->booked_on];
            }
        }

        return $proposals;
    }

    /** L'importo può essere diverso dal previsto: gli stipendi, per esempio, cambiano ogni mese */
    public function linkRecurring(RecurringExpense $expense, CarbonImmutable $month, BankTransaction $transaction): void
    {
        DB::transaction(function () use ($expense, $month, $transaction): void {
            $this->assertCanPayExpense($transaction);

            if (! $expense->isActiveIn($month)) {
                throw new BillingException("La voce «{$expense->name}» non è attiva in quel mese.");
            }

            $state = $expense->monthState($month);

            if ($state->isPaid()) {
                throw new BillingException("La voce «{$expense->name}» risulta già pagata in quel mese.");
            }

            $state->update(['bank_transaction_id' => $transaction->id, 'skipped' => false]);
        });
    }

    public function linkPlanned(PlannedExpense $expense, BankTransaction $transaction): void
    {
        DB::transaction(function () use ($expense, $transaction): void {
            $this->assertCanPayExpense($transaction);

            if ($expense->refresh()->bank_transaction_id !== null) {
                throw new BillingException('Questa spesa è già collegata a un altro movimento.');
            }

            $expense->update(['bank_transaction_id' => $transaction->id]);
        });
    }

    public function unlinkExpense(BankTransaction $transaction): void
    {
        $transaction->recurringMonth()->update(['bank_transaction_id' => null]);
        $transaction->plannedExpense()->update(['bank_transaction_id' => null]);
    }

    private function assertCanPayExpense(BankTransaction $transaction): void
    {
        $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());

        if ($transaction->isIncoming() || $transaction->is_internal_transfer) {
            throw new BillingException('Solo un\'uscita può pagare una spesa prevista.');
        }

        if ($transaction->isExpectedExpense() || $transaction->payments->isNotEmpty()) {
            throw new BillingException('Il movimento è già collegato a una spesa o a una fattura.');
        }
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

        return $query->with('transfer')->where('is_internal_transfer', false)
            ->doesntHave('payments')
            ->doesntHave('recurringMonth')
            ->doesntHave('plannedExpense');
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

<?php

namespace App\Services\Treasury;

use App\Domain\Billing\Cents;
use App\Domain\Treasury\BankMovement;
use App\Domain\Treasury\InvoiceCitation;
use App\Domain\Treasury\InvoiceMatcher;
use App\Domain\Treasury\OpenDue;
use App\Domain\Treasury\PendingTransfer;
use App\Domain\Treasury\TransferMatcher;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\InvoicePayment;
use App\Models\RecurringExpense;
use App\Models\User;
use App\Services\Billing\BillingException;
use App\Services\Billing\InvoicePayments;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Collega i movimenti della banca alle fatture emesse, alle voci ricorrenti e ai bonifici archiviati.
 *
 * Un collegamento si scrive come una scelta di "Collegato a": "f12" è una rata, "f12+f15" due rate pagate insieme,
 * "v3" una voce ricorrente, vuoto nessun collegamento.
 */
final class TransactionMatching
{
    public function __construct(private readonly InvoicePayments $payments) {}

    /**
     * Segna come incassate le fatture citate per numero in un bonifico, quando anche l'importo torna.
     *
     * @return int movimenti collegati
     */
    public function settleCited(?User $user = null): int
    {
        $dues = $this->openDues();

        if ($dues === []) {
            return 0;
        }

        $transactions = BankTransaction::query()->incoming()
            ->where('is_internal_transfer', false)
            ->doesntHave('payments')
            ->orderBy('booked_on')->orderBy('id')
            ->get()->keyBy('id');

        $movements = $transactions->map(self::movement(...))->values()->all();

        $proposals = InvoiceMatcher::propose($movements, $dues, onlyCited: true);

        foreach ($proposals as $id => $dueIds) {
            $this->connect($transactions[$id], self::invoiceLink($dueIds), $user);
        }

        return count($proposals);
    }

    /**
     * Collegamenti proposti per i movimenti di un file non ancora importato.
     *
     * @param  list<array{bookedOn: string, description: string, cents: int, isDuplicate: bool}>  $lines
     * @return array<int, string> posizione della riga => collegamento
     */
    public function suggestLinks(array $lines): array
    {
        $new = array_filter($lines, fn (array $line) => ! $line['isDuplicate']);
        $incoming = [];

        foreach ($new as $index => $line) {
            if ($line['cents'] > 0) {
                $incoming[] = new BankMovement($index, CarbonImmutable::parse($line['bookedOn']), $line['cents'], $line['description']);
            }
        }

        $links = array_map(self::invoiceLink(...), InvoiceMatcher::propose($incoming, $this->openDues()));
        $recurring = RecurringExpense::query()->with('months')->whereNotNull('amount')->get();
        $used = [];

        foreach ($new as $index => $line) {
            $month = CarbonImmutable::parse($line['bookedOn'])->startOfMonth();
            $key = fn (RecurringExpense $expense) => $month->format('Y-m').'|'.$expense->id;
            $candidates = $recurring->filter(fn (RecurringExpense $expense) => $expense->cents() > 0 && $expense->cents() === -$line['cents']
                && ! isset($used[$key($expense)]) && ! $expense->isPaidIn($month));

            if ($candidates->count() === 1) {
                $links[$index] = 'v'.$candidates->first()->id;
                $used[$key($candidates->first())] = true;
            }
        }

        return $links;
    }

    /**
     * Sostituisce il collegamento di un movimento. Una fattura collegata risulta incassata per intero anche se
     * l'importo è un po' diverso, una voce ricorrente risulta già pagata in quel mese.
     */
    public function connect(BankTransaction $transaction, string $link, ?User $user = null): void
    {
        DB::transaction(function () use ($transaction, $link, $user): void {
            $transaction = BankTransaction::query()->lockForUpdate()->findOrFail($transaction->getKey());
            $this->disconnect($transaction);

            if ($link === '') {
                return;
            }

            if (preg_match('/^v(\d+)$/', $link, $match) === 1 && ! $transaction->isIncoming()) {
                $expense = RecurringExpense::findOrFail((int) $match[1]);
                $transaction->update(['recurring_expense_id' => $expense->id]);
                $expense->setMonth($transaction->booked_on, ['paid' => true]);

                return;
            }

            if (preg_match('/^f\d+(\+f\d+)*$/', $link) !== 1 || ! $transaction->isIncoming()) {
                throw new BillingException('Collegamento non valido.');
            }

            $dues = InvoiceDue::query()->with(['invoice', 'payments'])->findMany(self::dueIds($link));

            foreach ($dues->sortBy('id') as $due) {
                $this->payments->collectFromBank($due, $transaction, $user);
            }
        });
    }

    /** Le fatture e le voci collegate tornano da incassare o da pagare */
    public function disconnect(BankTransaction $transaction): void
    {
        InvoicePayment::query()->where('bank_transaction_id', $transaction->id)->delete();

        if ($transaction->recurringExpense !== null) {
            $transaction->recurringExpense->setMonth($transaction->booked_on, ['paid' => false]);
            $transaction->update(['recurring_expense_id' => null]);
        }
    }

    /**
     * Rifà da capo i collegamenti tra i bonifici archiviati e le uscite dal conto: dipendono solo da date, importi
     * e nomi, quindi dopo ogni importazione o eliminazione il risultato è sempre coerente.
     */
    public function relinkTransfers(): void
    {
        DB::transaction(function (): void {
            $transfers = BankTransfer::query()->lockForUpdate()->get();
            $movements = $transfers->isEmpty() ? collect() : BankTransaction::query()->outgoing()
                ->whereIn('amount', $transfers->map(fn (BankTransfer $transfer) => Cents::toDecimal(-$transfer->cents()))->unique()->all())
                ->get();

            $links = TransferMatcher::propose(
                $transfers->map(fn (BankTransfer $transfer) => new PendingTransfer($transfer->id, $transfer->ordered_on, $transfer->cents(), $transfer->beneficiary_name))->all(),
                $movements->map(fn (BankTransaction $transaction) => new BankMovement($transaction->id, $transaction->booked_on, abs($transaction->cents()), $transaction->description))->all(),
            );

            $changed = $transfers->filter(fn (BankTransfer $transfer) => $transfer->bank_transaction_id !== ($links[$transfer->id] ?? null));

            // Prima si liberano i movimenti: ognuno può stare con un bonifico solo
            BankTransfer::query()->whereKey($changed->modelKeys())->update(['bank_transaction_id' => null]);

            foreach ($changed as $transfer) {
                if (isset($links[$transfer->id])) {
                    BankTransfer::query()->whereKey($transfer->id)->update(['bank_transaction_id' => $links[$transfer->id]]);
                }
            }
        });
    }

    /**
     * Fatture che un'entrata può pagare, per la scelta "Collegato a".
     *
     * @return Collection<string, string> collegamento => testo
     */
    public function invoiceChoices(): Collection
    {
        return collect($this->openDues())->mapWithKeys(fn (OpenDue $due) => [
            'f'.$due->id => "Fattura {$due->number}, {$due->contactName}, ".Cents::format($due->residualCents),
        ]);
    }

    /**
     * Per le entrate non collegate che citano fatture da incassare: il collegamento già pronto, da confermare.
     *
     * @param  Collection<int, BankTransaction>  $transactions
     * @return array<int, array{link: string, text: string, difference: int}> id del movimento => proposta;
     *                                                                        difference è quanto è arrivato in più o in meno
     */
    public function citedLinks(Collection $transactions): array
    {
        $citing = $transactions->filter(fn (BankTransaction $transaction) => $transaction->isIncoming() && ! $transaction->is_internal_transfer
            && $transaction->payments->isEmpty() && InvoiceCitation::numbersIn($transaction->description) !== []);
        $openDues = $citing->isEmpty() ? [] : $this->openDues();
        $links = [];

        foreach ($citing as $transaction) {
            $dues = InvoiceMatcher::citedDues(self::movement($transaction), $openDues);

            if ($dues === []) {
                continue;
            }

            $total = array_sum(array_map(fn (OpenDue $due) => $due->residualCents, $dues));
            $numbers = implode(' + ', array_map(fn (OpenDue $due) => $due->number, $dues));
            $links[$transaction->id] = [
                'link' => self::invoiceLink(array_map(fn (OpenDue $due) => $due->id, $dues)),
                'text' => (count($dues) === 1 ? "{$numbers}, {$dues[0]->contactName}, " : "{$numbers}, in tutto ").Cents::format($total),
                'difference' => $transaction->cents() - $total,
            ];
        }

        return $links;
    }

    /** @return Collection<string, string>  collegamento => testo */
    public function recurringChoices(): Collection
    {
        return RecurringExpense::query()->orderBy('id')->get()->toBase()->mapWithKeys(fn (RecurringExpense $expense) => ['v'.$expense->id => $expense->label()]);
    }

    /**
     * Collegamento attuale di un movimento e testo con cui mostrarlo.
     *
     * @return array{string, string}
     */
    public static function currentLink(BankTransaction $transaction): array
    {
        if ($transaction->recurringExpense !== null) {
            return ['v'.$transaction->recurringExpense->id, $transaction->recurringExpense->label()];
        }

        $dues = $transaction->payments->sortBy('invoice_due_id')->map(fn (InvoicePayment $payment) => $payment->due);

        return $dues->isEmpty()
            ? ['', '']
            : [self::invoiceLink($dues->pluck('id')->all()), 'Fattura '.$dues->map(fn (InvoiceDue $due) => $due->invoice->number)->implode(' + ')
                .($dues->count() === 1 ? ', '.$dues->first()->invoice->counterparty_name.', '.Cents::format($dues->first()->netCents()) : '')];
    }

    /**
     * Testo dei collegamenti proposti, per mostrarli prima di importare.
     *
     * @param  array<int, string>  $links
     * @return array<string, string> collegamento => testo
     */
    public function linkTexts(array $links): array
    {
        $links = array_values(array_unique(array_filter($links)));
        $choices = $this->invoiceChoices()->union($this->recurringChoices());
        $numbers = InvoiceDue::query()->with('invoice')->findMany(array_merge([], ...array_map(self::dueIds(...), array_filter($links, fn (string $link) => str_contains($link, '+')))))
            ->mapWithKeys(fn (InvoiceDue $due) => [$due->id => $due->invoice->number]);

        return array_combine($links, array_map(fn (string $link) => $choices->get($link)
            ?? 'Fattura '.implode(' + ', array_map(fn (int $id) => $numbers->get($id, '?'), self::dueIds($link))), $links));
    }

    private static function movement(BankTransaction $transaction): BankMovement
    {
        return new BankMovement($transaction->id, $transaction->booked_on, $transaction->cents(), $transaction->description);
    }

    /** @param  list<int>  $dueIds */
    private static function invoiceLink(array $dueIds): string
    {
        sort($dueIds);

        return implode('+', array_map(fn (int $id) => 'f'.$id, $dueIds));
    }

    /** @return list<int> */
    private static function dueIds(string $link): array
    {
        return array_map(fn (string $part) => (int) substr($part, 1), explode('+', $link));
    }

    /** @return list<OpenDue> */
    private function openDues(): array
    {
        return InvoiceDue::query()->open()
            ->whereHas('invoice', fn ($invoice) => $invoice->where('direction', Invoice::ISSUED))
            ->with(['invoice', 'payments'])
            ->orderByRaw('due_on is null')->orderBy('due_on')->orderBy('id')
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
}

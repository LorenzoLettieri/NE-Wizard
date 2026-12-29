<?php

namespace App\Services\Treasury;

use App\Domain\Treasury\InvoiceCitation;
use App\Domain\Treasury\InvoiceDates;
use App\Domain\Treasury\PartyMovement;
use App\Domain\Treasury\PartyName;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\BillingContact;
use App\Models\Invoice;
use App\Services\Billing\SupplierPayments;
use Illuminate\Support\Collection;

/**
 * Dà un nome ai bonifici: quelli ricevuti dai clienti e quelli fatti a fornitori e collaboratori.
 *
 * Il nome certo viene dalla fattura o dal bonifico collegato; altrimenti si cerca nella descrizione della banca.
 */
final class PartyMovements
{
    /** Come la banca scrive un pagamento a una persona: F24, commissioni e carte non lo sono */
    private const PAYMENT = '/^(VS\.?\s+DISP|DISP\s+DI\s+PAGAM)/i';

    /** Come lo scrivono altre banche. Anche gli stipendi possono uscire così, ma non sono un fornitore */
    private const OTHER_PAYMENT = '/^(DISPOSIZION|BONIFICO|BON\.)/i';

    public function __construct(
        private readonly TransferTracking $transfers,
        private readonly SupplierPayments $supplierPayments,
        private readonly ContactFinder $contacts,
    ) {}

    /** @return Collection<int, PartyMovement> */
    public function received(): Collection
    {
        $names = $this->contactNames(['cliente', 'entrambi']);
        $incoming = BankTransaction::query()->incoming()->where('is_internal_transfer', false)->with('payments.due.invoice.contact:id,name')->orderBy('booked_on')->orderBy('id')->get()->toBase();
        $dates = new InvoiceDates(Invoice::query()->where('direction', Invoice::ISSUED)->get(['id', 'number', 'issued_on'])->map(fn (Invoice $invoice) => [$invoice->number, $invoice->issued_on]));
        $incoming->each(fn (BankTransaction $transaction) => $dates->learn($transaction->description, $transaction->booked_on));

        return $incoming->map(function (BankTransaction $transaction) use ($names, $dates): PartyMovement {
            // Una volta per fattura, anche se il bonifico salda più rate
            $invoices = $transaction->payments->map(fn ($payment) => $payment->due->invoice)->unique('id')->values();
            // Un acconto può arrivare prima della fattura
            $days = $invoices->map(fn (Invoice $invoice) => max((int) $invoice->issued_on->diffInDays($transaction->booked_on), 0))->all()
                ?: $dates->writtenDays($transaction->description, $transaction->booked_on);

            return new PartyMovement(
                $invoices->first()?->contact->name ?? $this->nameIn($transaction->description, $names) ?? $this->writtenPayer($transaction->description),
                $transaction->booked_on,
                $transaction->cents(),
                $transaction->description,
                invoices: $invoices->pluck('number')->all() ?: array_map(fn (int $number) => $number.'/A', InvoiceCitation::numbersIn($transaction->description)),
                days: $days,
                estimatedDays: $days === [] ? $dates->estimatedDays($transaction->description, $transaction->booked_on) : [],
            );
        });
    }

    /**
     * Pagamenti usciti dal conto, più le ricevute che non si possono controllare perché precedenti ai movimenti caricati.
     *
     * @param  bool  $withPending  aggiunge i bonifici ancora da eseguire
     * @return Collection<int, PartyMovement>
     */
    public function sent(bool $withPending = false): Collection
    {
        $names = $this->contactNames(['fornitore', 'entrambi', 'altro']);
        $invoices = $this->supplierPayments->invoicesByTransfer();

        $transfers = BankTransfer::query()->with(['contact:id,name', 'transaction'])->orderBy('ordered_on')->orderBy('id')->get()->toBase()
            ->reject(fn (BankTransfer $transfer) => $transfer->transaction?->is_internal_transfer === true)
            ->filter(fn (BankTransfer $transfer) => $transfer->transaction !== null || $this->transfers->isBeforeCoverage($transfer) || ($withPending && $this->transfers->isPending($transfer)))
            ->map(function (BankTransfer $transfer) use ($invoices): PartyMovement {
                $on = $transfer->transaction?->booked_on ?? $transfer->ordered_on;
                $paid = $invoices->get($transfer->id, collect());

                return new PartyMovement(
                    $this->beneficiary($transfer),
                    $on,
                    $transfer->cents(),
                    (string) $transfer->description,
                    isPending: $transfer->transaction === null && ! $this->transfers->isBeforeCoverage($transfer),
                    isUnverified: $transfer->transaction === null && $this->transfers->isBeforeCoverage($transfer),
                    invoices: $paid->pluck('number')->all(),
                    days: $paid->map(fn (Invoice $invoice) => (int) $invoice->issued_on->diffInDays($on))->filter(fn (int $days) => $days >= 0)->values()->all(),
                    transferId: $transfer->id,
                );
            });

        $others = BankTransaction::query()->outgoing()->where('is_internal_transfer', false)->doesntHave('transfer')->with(['recurringExpense', 'category'])->orderBy('booked_on')->orderBy('id')->get()->toBase()
            ->filter(fn (BankTransaction $transaction) => preg_match(self::PAYMENT, $transaction->description) === 1
                || (preg_match(self::OTHER_PAYMENT, $transaction->description) === 1 && $transaction->category?->is_fixed_cost !== true))
            ->map(fn (BankTransaction $transaction) => new PartyMovement(
                $this->nameIn($transaction->description, $names) ?? $this->writtenBeneficiary($transaction),
                $transaction->booked_on,
                abs($transaction->cents()),
                (string) preg_replace('/^VS DISP\. TELEMATICHE\s+DIFTT\s*/i', '', $transaction->description),
            ));

        return $transfers->merge($others)->values();
    }

    /** Se la ricevuta riporta per errore il nostro IBAN, vale il nome scritto */
    private function beneficiary(BankTransfer $transfer): string
    {
        return $transfer->contact?->name ?? $this->contacts->find($transfer->iban, $transfer->beneficiary_name)?->name ?? $transfer->beneficiary_name;
    }

    /**
     * @param  list<string>  $roles
     * @return array<string, string> nome normalizzato => nome, dal più lungo: "Rossi Impianti" prima di "Rossi"
     */
    private function contactNames(array $roles): array
    {
        return BillingContact::query()->whereIn('role', $roles)->pluck('name')
            ->mapWithKeys(fn (string $name) => [PartyName::normalize($name) => $name])
            ->reject(fn (string $name, string $normalized) => $normalized === '')
            ->sortKeysUsing(fn (string $a, string $b) => strlen($b) <=> strlen($a))
            ->all();
    }

    /** @param  array<string, string>  $names */
    private function nameIn(string $description, array $names): ?string
    {
        $text = PartyName::normalize($description);

        foreach ($names as $normalized => $name) {
            // PHP trasforma in intero una chiave fatta di sole cifre
            if (PartyName::normalizedAppearsIn($text, (string) $normalized)) {
                return $name;
            }
        }

        return null;
    }

    private function writtenPayer(string $description): string
    {
        return preg_match('/^Da\s+([^;]{3,})/iu', $description, $match) === 1 ? mb_substr(trim($match[1]), 0, 40) : 'Altri accrediti';
    }

    private function writtenBeneficiary(BankTransaction $transaction): string
    {
        if (filled($transaction->recurringExpense?->name)) {
            return $transaction->recurringExpense->name;
        }

        return preg_match('/(?:DIFT[TS]|A FAVORE DI|BENEFICIARIO:?)\s+(.{3,})$/iu', $transaction->description, $match) === 1
            ? implode(' ', array_slice(preg_split('/[\s;,]+/', $match[1]) ?: [], 0, 3))
            : 'Pagamento istantaneo da identificare';
    }
}

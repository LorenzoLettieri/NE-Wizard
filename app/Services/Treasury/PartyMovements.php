<?php

namespace App\Services\Treasury;

use App\Domain\Treasury\InvoiceDates;
use App\Domain\Treasury\PartyMovement;
use App\Domain\Treasury\PartyName;
use App\Models\BankTransaction;
use App\Models\BankTransfer;
use App\Models\BillingContact;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Dà un nome ai bonifici: quelli ricevuti dai clienti e quelli fatti a fornitori e collaboratori.
 *
 * Il nome certo viene dalla fattura o dal bonifico abbinato; altrimenti si cerca nella descrizione della banca.
 */
final class PartyMovements
{
    /** Come le banche scrivono i bonifici in uscita: F24, commissioni e carte non sono pagamenti a fornitori */
    private const OUTGOING_TRANSFER = '/^(VS\.?\s+DISP|DISP(OSIZIONE|\.)?\s+DI\s+PAGAM|DISPOSIZION|BONIFICO|BON\.)/i';

    /** @return Collection<int, PartyMovement> */
    public function received(?CarbonImmutable $from = null, ?CarbonImmutable $to = null): Collection
    {
        $names = $this->contactNames(['cliente', 'entrambi']);
        $incoming = BankTransaction::query()->incoming()->where('is_internal_transfer', false)->with('payments.due.invoice.contact:id,name')->orderBy('booked_on')->get();
        $dates = new InvoiceDates(Invoice::query()->where('direction', Invoice::ISSUED)->get(['id', 'number', 'issued_on'])->map(fn (Invoice $invoice) => [$invoice->number, $invoice->issued_on]));
        $incoming->each(fn (BankTransaction $transaction) => $dates->learn($transaction->description, $transaction->booked_on));

        return $incoming->toBase()
            ->filter(fn (BankTransaction $transaction) => $this->isWithin($transaction->booked_on, $from, $to))
            ->map(function (BankTransaction $transaction) use ($names, $dates): PartyMovement {
                $days = $this->invoiceDays($transaction) ?: $dates->writtenDays($transaction->description, $transaction->booked_on);

                return new PartyMovement(
                    $this->invoiceContact($transaction) ?? $this->nameIn($transaction->description, $names) ?? $this->writtenPayer($transaction->description),
                    $transaction->booked_on,
                    $transaction->cents(),
                    $transaction->description,
                    days: $days,
                    estimatedDays: $days === [] ? $dates->estimatedDays($transaction->description, $transaction->booked_on) : [],
                );
            })
            ->values();
    }

    /** @return Collection<int, PartyMovement> */
    public function sent(?CarbonImmutable $from = null, ?CarbonImmutable $to = null): Collection
    {
        $names = $this->contactNames(['fornitore', 'entrambi', 'altro']);

        $movements = BankTransaction::query()->outgoing()->where('is_internal_transfer', false)
            ->with(['payments.due.invoice.contact:id,name', 'transfer.contact:id,name', 'category'])
            ->when($from, fn (Builder $query) => $query->where('booked_on', '>=', $from->toDateString()))
            ->when($to, fn (Builder $query) => $query->where('booked_on', '<=', $to->toDateString()))
            ->get()->toBase()
            ->map(function (BankTransaction $transaction) use ($names): ?PartyMovement {
                $transfer = $transaction->transfer;
                $name = ($transfer === null ? null : $this->beneficiary($transfer))
                    ?? $this->invoiceContact($transaction)
                    ?? $this->nameIn($transaction->description, $names)
                    ?? $this->writtenBeneficiary($transaction);

                return $name === null ? null : new PartyMovement(
                    $name,
                    $transaction->booked_on,
                    abs($transaction->cents()),
                    $transfer?->description ?: $transaction->description,
                    days: $this->invoiceDays($transaction),
                    transferId: $transfer?->id,
                );
            })
            ->filter();

        return $movements->merge($this->unlinkedTransfers($from, $to))->values();
    }

    /**
     * Ricevute senza un movimento: quelle precedenti ai dati della banca valgono come pagate, le altre sono in attesa.
     *
     * @return Collection<int, PartyMovement>
     */
    private function unlinkedTransfers(?CarbonImmutable $from, ?CarbonImmutable $to): Collection
    {
        $firstMovement = BankTransaction::query()->orderBy('booked_on')->first(['id', 'booked_on'])?->booked_on;

        return BankTransfer::query()->pending()->with('contact:id,name')->get()->toBase()
            ->filter(fn (BankTransfer $transfer) => $this->isWithin($transfer->ordered_on, $from, $to))
            ->map(function (BankTransfer $transfer) use ($firstMovement): PartyMovement {
                $isOld = $firstMovement !== null && $transfer->ordered_on->lt($firstMovement);

                return new PartyMovement(
                    $this->beneficiary($transfer),
                    $transfer->ordered_on,
                    $transfer->cents(),
                    (string) $transfer->description,
                    isPending: ! $isOld,
                    isUnverified: $isOld,
                    transferId: $transfer->id,
                );
            });
    }

    private function isWithin(CarbonImmutable $day, ?CarbonImmutable $from, ?CarbonImmutable $to): bool
    {
        return ($from === null || $day->gte($from)) && ($to === null || $day->lte($to));
    }

    private function beneficiary(BankTransfer $transfer): string
    {
        return $transfer->contact?->name ?? $transfer->beneficiary_name;
    }

    private function invoiceContact(BankTransaction $transaction): ?string
    {
        return $transaction->payments->first()?->due->invoice->contact->name;
    }

    /** @return list<int>  una volta per fattura, anche se il bonifico salda più rate */
    private function invoiceDays(BankTransaction $transaction): array
    {
        return $transaction->payments
            ->map(fn (InvoicePayment $payment) => $payment->due->invoice)
            ->unique('id')
            // Un acconto può arrivare prima della fattura
            ->map(fn (Invoice $invoice) => max((int) $invoice->issued_on->diffInDays($transaction->booked_on), 0))
            ->values()->all();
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
        return preg_match('/^Da\s+([^;]{3,})/iu', $description, $match) === 1 ? Str::limit(trim($match[1]), 60) : 'Altri accrediti';
    }

    private function writtenBeneficiary(BankTransaction $transaction): ?string
    {
        // Gli stipendi escono come bonifici ma non sono un fornitore: stanno tra le spese per tipo
        if (preg_match(self::OUTGOING_TRANSFER, $transaction->description) !== 1 || $transaction->category?->is_fixed_cost) {
            return null;
        }

        $name = preg_match('/(?:DIFT[TS]|A FAVORE DI|BENEFICIARIO:?)\s+(.{3,})$/iu', $transaction->description, $match) === 1 ? $match[1] : '';

        return $name === '' ? 'Da identificare' : implode(' ', array_slice(preg_split('/[\s;,]+/', $name) ?: [], 0, 3));
    }
}

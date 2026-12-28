<?php

namespace App\Services\Billing;

use App\Domain\Billing\Cents;
use App\Domain\Billing\DueLine;
use App\Domain\Billing\InvoiceKey;
use App\Models\BillingContact;
use App\Models\Invoice;
use App\Models\InvoiceDue;
use App\Models\InvoicePayment;
use App\Models\Media;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Unico punto che scrive le fatture e le loro rate: il form e le importazioni passano da qui,
 * così duplicati, rate e note di credito seguono sempre le stesse regole.
 */
final class InvoiceWriter
{
    public function create(InvoiceData $data): Invoice
    {
        $this->assertCoherent($data);

        return $this->guardDuplicates($data, function () use ($data): Invoice {
            $contact = BillingContact::findOrFail($data->contactId);

            $invoice = Invoice::create($this->attributes($data, $contact) + [
                'direction' => $data->direction,
                'source' => $data->source,
                'source_file' => $data->sourceFile,
            ]);

            $this->syncDues($invoice, $data->dues);
            $contact->ensureRoleFor($data->direction);

            if ($invoice->isCreditNote()) {
                $this->linkCreditNote($invoice, $data->creditedInvoiceId);
            } else {
                $this->linkPendingCreditNotes($invoice);
            }

            return $invoice->refresh();
        });
    }

    public function update(Invoice $invoice, InvoiceData $data): Invoice
    {
        $this->assertCoherent($data);

        return $this->guardDuplicates($data, function () use ($invoice, $data): Invoice {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->getKey());

            if ($invoice->direction !== $data->direction || $invoice->isCreditNote() !== $data->isCreditNote()) {
                throw new BillingException('Direzione e tipo di documento non si possono cambiare: elimina la fattura e registrala di nuovo.');
            }

            if ($invoice->hasLockedAmounts()) {
                $this->assertDocumentUnchanged($invoice, $data);
            }

            if ($invoice->billing_contact_id !== $data->contactId && $invoice->creditNotes()->exists()) {
                throw new BillingException('Questa fattura ha una nota di credito collegata: il contatto non si può cambiare.');
            }

            $creditBefore = [$invoice->payable_amount, $invoice->credited_invoice_id, $invoice->credited_invoice_number, $invoice->billing_contact_id];
            $contact = BillingContact::findOrFail($data->contactId);

            $attributes = $this->attributes($data, $contact);

            // Senza cambio di contatto la controparte resta quella del documento, anche se la rubrica è cambiata
            if ($invoice->billing_contact_id === $data->contactId) {
                unset($attributes['counterparty_name'], $attributes['counterparty_vat']);
            }

            $invoice->update($attributes);
            $this->syncDues($invoice, $data->dues);
            $contact->ensureRoleFor($data->direction);

            if ($invoice->isCreditNote()) {
                $creditAfter = [$invoice->payable_amount, $data->creditedInvoiceId, $invoice->credited_invoice_number, $invoice->billing_contact_id];

                // Se nulla è cambiato restano le riduzioni già applicate, comprese quelle spostate a mano
                if ($creditBefore !== $creditAfter) {
                    $invoice->creditApplications()->delete();
                    $invoice->update(['credited_invoice_id' => null]);
                    $this->linkCreditNote($invoice, $data->creditedInvoiceId);
                }
            } else {
                // Numero o data corretti possono farla corrispondere a una nota di credito in attesa
                $this->linkPendingCreditNotes($invoice);
            }

            return $invoice->refresh();
        });
    }

    /**
     * Elimina la fattura con rate, incassi e allegati. I file si tolgono solo a eliminazione riuscita:
     * un file rimasto è recuperabile, una fattura senza il suo PDF no.
     */
    public function delete(Invoice $invoice): void
    {
        $media = DB::transaction(function () use ($invoice) {
            $media = $invoice->media()->get();
            $invoice->media()->delete();
            $invoice->delete();

            return $media;
        });

        $media->each(function (Media $file): void {
            try {
                $file->deleteStoredFilesIfPresentOrFail();
            } catch (Throwable $exception) {
                report($exception);
            }
        });
    }

    public function dedupeKey(InvoiceData $data): string
    {
        return $data->direction === Invoice::ISSUED
            ? InvoiceKey::issued($data->issuedOn, $data->isCreditNote(), $data->number)
            : InvoiceKey::received($data->contactId, $data->issuedOn, $data->isCreditNote(), $data->number);
    }

    /** @param  callable(): Invoice  $write */
    private function guardDuplicates(InvoiceData $data, callable $write): Invoice
    {
        try {
            return DB::transaction($write);
        } catch (UniqueConstraintViolationException $exception) {
            throw new DuplicateInvoiceException(sprintf(
                '%s %s del %s è già registrata.',
                $data->isCreditNote() ? 'La nota di credito' : 'La fattura',
                $data->number,
                $data->issuedOn->format('d/m/Y'),
            ), previous: $exception);
        }
    }

    /** @return array<string, mixed> */
    private function attributes(InvoiceData $data, BillingContact $contact): array
    {
        return [
            'document_type' => $data->documentType,
            'number' => trim($data->number),
            'issued_on' => $data->issuedOn,
            'billing_contact_id' => $contact->id,
            'counterparty_name' => $contact->name,
            'counterparty_vat' => $contact->vat_number,
            'taxable_amount' => $data->taxableCents === null ? null : Cents::toDecimal($data->taxableCents),
            'vat_amount' => $data->vatCents === null ? null : Cents::toDecimal($data->vatCents),
            'withholding_amount' => Cents::toDecimal($data->withholdingCents),
            'total_amount' => Cents::toDecimal($data->totalCents),
            'payable_amount' => Cents::toDecimal($data->payableCents),
            'vat_code' => $data->vatCode,
            'split_payment' => $data->splitPayment,
            'description' => $data->description,
            'credited_invoice_number' => $data->isCreditNote() ? $data->creditedNumber : null,
            'credited_invoice_date' => $data->isCreditNote() ? $data->creditedDate : null,
            'dedupe_key' => $this->dedupeKey($data),
        ];
    }

    private function assertCoherent(InvoiceData $data): void
    {
        if (! isset(Invoice::DIRECTIONS[$data->direction], Invoice::DOCUMENT_TYPES[$data->documentType])) {
            throw new BillingException('Tipo di documento non gestito.');
        }

        if (trim($data->number) === '') {
            throw new BillingException('Il numero della fattura è obbligatorio.');
        }

        if ($data->totalCents < 0 || $data->payableCents < 0) {
            throw new BillingException('Gli importi non possono essere negativi.');
        }

        if ($data->isCreditNote()) {
            if ($data->dues !== []) {
                throw new BillingException('Una nota di credito non ha scadenze.');
            }

            return;
        }

        $dues = array_map(fn (DueLine $line) => $line->amountCents, $data->dues);

        if ($dues !== [] && min($dues) <= 0) {
            throw new BillingException('Ogni rata deve avere un importo maggiore di zero.');
        }

        if (array_sum($dues) !== $data->payableCents) {
            throw new BillingException(sprintf(
                'La somma delle rate (%s) è diversa dall\'importo da pagare (%s).',
                Cents::format(array_sum($dues)),
                Cents::format($data->payableCents),
            ));
        }
    }

    private function assertDocumentUnchanged(Invoice $invoice, InvoiceData $data): void
    {
        $same = $invoice->document_type === $data->documentType
            && $invoice->number === trim($data->number)
            && $invoice->issued_on->equalTo($data->issuedOn)
            && $invoice->billing_contact_id === $data->contactId
            && Cents::from($invoice->total_amount) === $data->totalCents
            && Cents::from($invoice->payable_amount) === $data->payableCents
            && ($invoice->taxable_amount === null ? null : Cents::from($invoice->taxable_amount)) === $data->taxableCents
            && ($invoice->vat_amount === null ? null : Cents::from($invoice->vat_amount)) === $data->vatCents;

        if (! $same) {
            throw new BillingException('I dati di una fattura elettronica importata non si modificano: si possono cambiare solo scadenze, causale e allegati.');
        }
    }

    /** @param  list<DueLine>  $lines */
    private function syncDues(Invoice $invoice, array $lines): void
    {
        $existing = $invoice->dues()->with('payments')->lockForUpdate()->get()->keyBy('id');

        foreach ($lines as $line) {
            $attributes = [
                'amount' => Cents::toDecimal($line->amountCents),
                'due_on' => $line->dueOn,
                'expected_on' => $line->expectedOn,
            ];

            /** @var InvoiceDue|null $due */
            $due = $line->id === null ? null : $existing->pull($line->id);

            if ($due === null) {
                $invoice->dues()->create($attributes);

                continue;
            }

            if ($line->amountCents < $due->paidCents()) {
                throw new BillingException(sprintf(
                    'Una rata non può scendere sotto quanto già pagato (%s).',
                    Cents::format($due->paidCents()),
                ));
            }

            $due->update($attributes);
        }

        foreach ($existing as $due) {
            if ($due->payments->isNotEmpty()) {
                throw new BillingException('Una rata con pagamenti registrati non si può togliere: annulla prima i pagamenti.');
            }

            $due->delete();
        }
    }

    /** Collega la nota di credito alla sua fattura, se esiste, e ne riduce il residuo */
    private function linkCreditNote(Invoice $note, ?int $chosenInvoiceId = null): void
    {
        $target = $chosenInvoiceId === null ? $this->findCreditedInvoice($note) : Invoice::findOrFail($chosenInvoiceId);

        if ($target === null) {
            return;
        }

        if ($target->isCreditNote() || $target->direction !== $note->direction || $target->billing_contact_id !== $note->billing_contact_id) {
            throw new BillingException('La nota di credito va collegata a una fattura dello stesso contatto.');
        }

        $note->update([
            'credited_invoice_id' => $target->id,
            'credited_invoice_number' => $note->credited_invoice_number ?? $target->number,
        ]);

        $remaining = Cents::from($note->payable_amount);

        // Si parte dalla rata più lontana: quelle vicine restano da incassare come previsto.
        // Una rata senza scadenza è la più lontana di tutte.
        $dues = $target->dues()->with('payments')->lockForUpdate()->get()->reverse();

        foreach ($dues as $due) {
            $applied = min($remaining, $due->residualCents());

            if ($applied <= 0) {
                continue;
            }

            $due->payments()->create([
                'amount' => Cents::toDecimal($applied),
                'paid_on' => $note->issued_on,
                'source' => InvoicePayment::SOURCE_CREDIT_NOTE,
                'credit_note_id' => $note->id,
                'user_id' => auth()->id(),
            ]);

            $remaining -= $applied;
        }
    }

    private function findCreditedInvoice(Invoice $note): ?Invoice
    {
        if (blank($note->credited_invoice_number)) {
            return null;
        }

        $number = InvoiceKey::normalizeNumber($note->credited_invoice_number);

        $candidates = Invoice::query()
            ->invoicesOnly()
            ->where('direction', $note->direction)
            ->where('billing_contact_id', $note->billing_contact_id)
            ->where('issued_on', '<=', $note->issued_on->toDateString())
            ->orderByDesc('issued_on')
            ->get()
            ->filter(fn (Invoice $invoice) => InvoiceKey::normalizeNumber($invoice->number) === $number);

        if ($note->credited_invoice_date === null) {
            return $candidates->first();
        }

        // Lo stesso numero può tornare ogni anno: la data scritta nella nota decide quale fattura è
        return $candidates->first(fn (Invoice $invoice) => $invoice->issued_on->equalTo($note->credited_invoice_date))
            ?? $candidates->first(fn (Invoice $invoice) => $invoice->issued_on->year === $note->credited_invoice_date->year);
    }

    /** Note di credito arrivate prima della loro fattura */
    private function linkPendingCreditNotes(Invoice $invoice): void
    {
        Invoice::query()
            ->where('document_type', Invoice::CREDIT_NOTE_TYPE)
            ->where('direction', $invoice->direction)
            ->where('billing_contact_id', $invoice->billing_contact_id)
            ->whereNull('credited_invoice_id')
            ->whereNotNull('credited_invoice_number')
            ->whereDoesntHave('creditApplications')
            ->get()
            ->filter(fn (Invoice $note) => $this->findCreditedInvoice($note)?->is($invoice) ?? false)
            ->each(fn (Invoice $note) => $this->linkCreditNote($note));
    }
}

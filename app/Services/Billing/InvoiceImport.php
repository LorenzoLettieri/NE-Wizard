<?php

namespace App\Services\Billing;

use App\Domain\Billing\DueLine;
use App\Domain\Billing\InvoiceKey;
use App\Domain\Treasury\PartyName;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\Invoice;
use App\Models\User;
use App\Services\Treasury\TransactionMatching;
use App\Support\Billing\BillingClock;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Importa le fatture elettroniche, emesse e ricevute insieme. Quelle già registrate si saltano.
 */
final class InvoiceImport
{
    /** @var Collection<int, BillingContact> */
    private Collection $contacts;

    public function __construct(
        private readonly IssuedInvoices $issued,
        private readonly InvoiceWriter $writer,
        private readonly TransactionMatching $matching,
        private readonly FatturaPaReader $reader = new FatturaPaReader,
        private readonly InvoiceFileExtractor $extractor = new InvoiceFileExtractor,
    ) {}

    /** @param  list<array{path: string, name: string}>  $uploads */
    public function import(array $uploads, ?User $user = null): InvoiceImportResult
    {
        $extracted = $this->extractor->extract($uploads);
        $result = new InvoiceImportResult(array_map(fn (array $problem) => "{$problem['file']} ({$problem['reason']})", $extracted['problems']));
        $documents = $this->read($extracted['documents'], $result);

        return DB::transaction(function () use ($documents, $result, $user): InvoiceImportResult {
            $settings = BillingSetting::current();

            if (! $settings->identifiesCompany() && $documents !== []) {
                $result->company = $this->identifyCompany($settings, array_column($documents, 0));
            }

            $this->contacts = BillingContact::query()->orderBy('id')->get();

            foreach ($documents as [$invoice, $file]) {
                $this->register($invoice, $file, $settings, $result, $user);
            }

            $result->settled = $this->matching->settleCited($user);

            return $result;
        });
    }

    /**
     * @param  list<array{name: string, xml: string}>  $files
     * @return list<array{ParsedInvoice, string}> le fatture prima delle note di credito, così la nota trova quella da ridurre
     */
    private function read(array $files, InvoiceImportResult $result): array
    {
        $documents = [];

        foreach ($files as $file) {
            try {
                // Null per i metadati e le notifiche dell'Agenzia
                foreach ($this->reader->read($file['xml']) ?? [] as $invoice) {
                    $documents[] = [$invoice, $file['name']];
                }
            } catch (BillingException $exception) {
                $result->unread[] = "{$file['name']} ({$exception->getMessage()})";
            }
        }

        usort($documents, fn (array $a, array $b) => [$a[0]->isCreditNote(), $a[0]->issuedOn, $a[0]->number] <=> [$b[0]->isCreditNote(), $b[0]->issuedOn, $b[0]->number]);

        return $documents;
    }

    /**
     * Alla prima importazione la nostra azienda è l'unica presente in tutte le fatture.
     *
     * @param  list<ParsedInvoice>  $invoices
     */
    private function identifyCompany(BillingSetting $settings, array $invoices): string
    {
        $id = fn (ParsedParty $party) => $party->vatNumber ?? $party->taxCode;
        $common = array_unique(array_filter([$id($invoices[0]->seller), $id($invoices[0]->buyer)]));

        foreach ($invoices as $invoice) {
            $common = array_intersect($common, [$id($invoice->seller), $id($invoice->buyer)]);
        }

        if (count($common) !== 1) {
            throw new BillingException('Non capisco quale azienda sei: scrivi prima la tua partita IVA in «Dati azienda» e ricarica il file.');
        }

        // Chi emette scrive i propri dati per intero: valgono più di quelli scritti dai fornitori
        $own = collect($invoices)->map(fn (ParsedInvoice $invoice) => $invoice->seller)->first(fn (ParsedParty $party) => $id($party) === reset($common))
            ?? $invoices[0]->buyer;

        $settings->update([
            'company_name' => $own->name,
            'vat_number' => $own->vatNumber,
            'tax_code' => $own->taxCode,
        ] + $own->addressAttributes());

        return $own->name;
    }

    private function register(ParsedInvoice $invoice, string $file, BillingSetting $settings, InvoiceImportResult $result, ?User $user): void
    {
        $isSeller = $invoice->seller->matches($settings->vat_number, $settings->tax_code);
        $isBuyer = $invoice->buyer->matches($settings->vat_number, $settings->tax_code);

        if (! $isSeller && ! $isBuyer) {
            $result->others++;

            return;
        }

        $problem = $this->problem($invoice, $isSeller && $isBuyer);

        if ($problem !== null) {
            $result->unread[] = "{$invoice->number} ({$problem})";

            return;
        }

        $party = $isSeller ? $invoice->buyer : $invoice->seller;
        $contact = $this->findContact($party);

        if ($this->isRegistered($invoice, $isSeller, $contact)) {
            $result->duplicates++;

            return;
        }

        $data = $this->invoiceData($invoice, $file, $isSeller, $this->saveContact($contact, $party, $isSeller, $result)->id);

        if ($isSeller) {
            $this->issued->create($data, $user);
            $result->issued++;
            $result->installments += count($invoice->dues) > 1 ? 1 : 0;
        } else {
            $this->writer->create($data);
            $result->received++;
        }
    }

    private function problem(ParsedInvoice $invoice, bool $isOwn): ?string
    {
        return match (true) {
            in_array($invoice->documentType, ['TD16', 'TD17', 'TD18', 'TD19', 'TD20'], true) => 'integrazione o autofattura: il costo è già nella fattura del fornitore',
            ! isset(Invoice::DOCUMENT_TYPES[$invoice->documentType]) => "tipo di documento {$invoice->documentType} non gestito",
            $isOwn => 'fattura emessa a noi stessi',
            $invoice->issuedOn->gt(BillingClock::today()) => 'la data è nel futuro',
            default => null,
        };
    }

    private function isRegistered(ParsedInvoice $invoice, bool $isSeller, ?BillingContact $contact): bool
    {
        // Un fornitore che non c'è ancora in rubrica non può avere fatture registrate
        if (! $isSeller && $contact === null) {
            return false;
        }

        return Invoice::query()->where('dedupe_key', $isSeller
            ? InvoiceKey::issued($invoice->issuedOn, $invoice->isCreditNote(), $invoice->number)
            : InvoiceKey::received($contact->id, $invoice->issuedOn, $invoice->isCreditNote(), $invoice->number))->exists();
    }

    private function invoiceData(ParsedInvoice $invoice, string $file, bool $isSeller, int $contactId): InvoiceData
    {
        $dues = $invoice->dues;

        // Una fattura emessa ha una scadenza sola: con più rate vale l'ultima
        if ($isSeller && count($dues) > 1) {
            $dues = [new DueLine($invoice->payableCents, collect($dues)->max('dueOn'))];
        }

        return new InvoiceData(
            direction: $isSeller ? Invoice::ISSUED : Invoice::RECEIVED,
            documentType: $invoice->documentType,
            number: $invoice->number,
            issuedOn: $invoice->issuedOn,
            contactId: $contactId,
            totalCents: $invoice->totalCents,
            payableCents: $invoice->payableCents,
            dues: $dues,
            taxableCents: $invoice->taxableCents,
            vatCents: $invoice->vatCents,
            withholdingCents: $invoice->withholdingCents,
            vatCode: $invoice->vatCode,
            splitPayment: $invoice->splitPayment,
            description: $invoice->description,
            source: Invoice::SOURCE_XML,
            sourceFile: mb_substr($file, -255),
            creditedNumber: $invoice->creditedNumber,
            creditedDate: $invoice->creditedDate,
        );
    }

    /** Partita IVA, poi codice fiscale, poi nome */
    private function findContact(ParsedParty $party): ?BillingContact
    {
        if ($party->vatNumber !== null) {
            $sameVat = $this->contacts->where('vat_number', $party->vatNumber);
            // Nei gruppi IVA la partita IVA è condivisa: il codice fiscale distingue le società
            $match = $sameVat->firstWhere('tax_code', $party->taxCode)
                ?? $sameVat->first(fn (BillingContact $contact) => blank($contact->tax_code) || $party->taxCode === null);

            if ($match !== null) {
                return $match;
            }
        }

        if ($party->taxCode !== null) {
            $match = $this->contacts->first(fn (BillingContact $contact) => $contact->tax_code === $party->taxCode
                && (blank($contact->vat_number) || $party->vatNumber === null || $contact->vat_number === $party->vatNumber));

            if ($match !== null) {
                return $match;
            }
        }

        // Il nome da solo vale solo per contatti senza dati fiscali: due aziende possono chiamarsi allo stesso modo
        return $this->contacts->first(fn (BillingContact $contact) => blank($contact->vat_number) && blank($contact->tax_code) && PartyName::same($contact->name, $party->name));
    }

    /** Un contatto già in rubrica si completa con i dati che gli mancano, senza cambiare quelli scritti a mano */
    private function saveContact(?BillingContact $contact, ParsedParty $party, bool $isClient, InvoiceImportResult $result): BillingContact
    {
        $taxIds = array_filter(['vat_number' => $party->vatNumber, 'tax_code' => $party->taxCode]);

        if ($contact === null) {
            $contact = BillingContact::create($taxIds + $party->addressAttributes() + [
                'name' => $party->name,
                'role' => $isClient ? 'cliente' : 'fornitore',
                'country' => $party->country,
                'sdi_code' => $isClient ? $party->sdiCode : null,
                'pec' => $isClient ? $party->pec : null,
                'phone' => $party->phone,
            ])->refresh();
            $this->contacts->push($contact);
            $result->newContacts++;

            return $contact;
        }

        // Il civico appartiene alla sua via: non si aggiunge a un indirizzo diverso
        $found = $taxIds + (filled($contact->address) ? array_diff_key($party->addressAttributes(), ['address' => 1, 'street_number' => 1]) : $party->addressAttributes());
        $contact->update(array_filter($found, fn (?string $value, string $field) => filled($value) && blank($contact->{$field}), ARRAY_FILTER_USE_BOTH));

        return $contact;
    }
}

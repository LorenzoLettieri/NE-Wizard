<?php

namespace App\Services\Billing;

use App\Domain\Billing\Cents;
use App\Domain\Billing\DueLine;
use App\Domain\Billing\InvoiceKey;
use App\Models\BillingContact;
use App\Models\BillingSetting;
use App\Models\Invoice;
use App\Support\Billing\BillingClock;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Importa le fatture elettroniche: analyze() prepara il piano senza scrivere, apply() lo scrive tutto o niente.
 */
final class InvoiceImport
{
    /** @var Collection<int, BillingContact> */
    private Collection $contacts;

    public function __construct(
        private readonly InvoiceWriter $writer,
        private readonly FatturaPaReader $reader = new FatturaPaReader,
        private readonly InvoiceFileExtractor $extractor = new InvoiceFileExtractor,
    ) {}

    /**
     * @param  list<array{path: string, name: string}>  $uploads
     * @return array{fatal: ?string, invoices: list<array<string, mixed>>, existing: list<array<string, mixed>>, contacts: array<string, array<string, mixed>>, skipped: list<array{file: string, reason: string}>, ignored: int, hash: string}
     */
    public function analyze(array $uploads): array
    {
        $plan = ['fatal' => null, 'invoices' => [], 'existing' => [], 'contacts' => [], 'skipped' => [], 'ignored' => 0, 'hash' => ''];
        $settings = BillingSetting::current();

        if (! $settings->identifiesCompany()) {
            return ['fatal' => 'Prima di importare compila i dati azienda: servono a distinguere le fatture emesse da quelle ricevute.'] + $plan;
        }

        try {
            $extracted = $this->extractor->extract($uploads);
        } catch (BillingException $exception) {
            return ['fatal' => $exception->getMessage()] + $plan;
        }

        $plan['skipped'] = $extracted['problems'];
        $plan['ignored'] = $extracted['ignored'];
        $this->contacts = BillingContact::query()->orderBy('id')->get();
        $candidates = [];

        foreach ($extracted['documents'] as $document) {
            try {
                $invoices = $this->reader->read($document['xml']);
            } catch (BillingException $exception) {
                $plan['skipped'][] = ['file' => $document['name'], 'reason' => $exception->getMessage()];

                continue;
            }

            if ($invoices === null) {
                $plan['ignored']++;

                continue;
            }

            foreach ($invoices as $invoice) {
                $entry = $this->classify($invoice, $document['name'], $settings);

                if (is_string($entry)) {
                    $plan['skipped'][] = ['file' => $document['name'].' · '.$invoice->number, 'reason' => $entry];

                    continue;
                }

                // Un documento già visto nello stesso caricamento conta una volta sola
                $candidates[$entry['key']] ??= $entry;
            }
        }

        $known = $this->existingInvoices(array_keys($candidates));

        foreach ($candidates as $key => $entry) {
            if (! isset($known[$key])) {
                $plan['invoices'][] = $entry;

                if ($entry['contactId'] === null) {
                    $plan['contacts'][$entry['contactKey']] ??= $entry['newContact'];
                }

                continue;
            }

            $registered = Cents::from($known[$key]->total_amount);
            $plan['existing'][] = [
                'number' => $entry['data']['number'],
                'issuedOn' => $entry['data']['issuedOn'],
                'counterparty' => $entry['counterparty'],
                'direction' => $entry['data']['direction'],
                'difference' => $registered === $entry['data']['totalCents'] ? null : [$registered, $entry['data']['totalCents']],
            ];
        }

        // Fatture prima delle note di credito, così la nota trova la fattura da ridurre
        usort($plan['invoices'], fn (array $a, array $b) => [$a['isCreditNote'], $a['data']['issuedOn'], $a['key']] <=> [$b['isCreditNote'], $b['data']['issuedOn'], $b['key']]);
        $plan['hash'] = hash('sha256', serialize([$plan['invoices'], $plan['contacts'], $plan['existing'], $plan['skipped']]));

        return $plan;
    }

    /** @return array{invoices: int, contacts: int, unlinkedNotes: int} */
    public function apply(array $plan): array
    {
        return DB::transaction(function () use ($plan): array {
            $created = array_map(fn (array $attributes) => BillingContact::create($attributes)->id, $plan['contacts']);
            $unlinked = 0;

            foreach ($plan['invoices'] as $entry) {
                $data = $entry['data'];
                $data['contactId'] = $entry['contactId'] ?? $created[$entry['contactKey']];
                $data['issuedOn'] = BillingClock::day($data['issuedOn']);
                $data['creditedDate'] = BillingClock::day($data['creditedDate']);
                $data['dues'] = array_map(fn (array $due) => new DueLine($due[0], BillingClock::day($due[1])), $data['dues']);

                $invoice = $this->writer->create(new InvoiceData(...$data));

                if ($invoice->isCreditNote() && $invoice->unappliedCreditCents() > 0) {
                    $unlinked++;
                }
            }

            return ['invoices' => count($plan['invoices']), 'contacts' => count($created), 'unlinkedNotes' => $unlinked];
        });
    }

    /** @return array<string, mixed>|string  la fattura da importare, oppure il motivo per cui si esclude */
    private function classify(ParsedInvoice $invoice, string $file, BillingSetting $settings): array|string
    {
        if (! isset(Invoice::DOCUMENT_TYPES[$invoice->documentType])) {
            return in_array($invoice->documentType, ['TD16', 'TD17', 'TD18', 'TD19', 'TD20'], true)
                ? "Integrazione o autofattura ({$invoice->documentType}): il costo è già nella fattura del fornitore."
                : "Tipo di documento {$invoice->documentType} non gestito.";
        }

        $isSeller = $invoice->seller->matches($settings->vat_number, $settings->tax_code);
        $isBuyer = $invoice->buyer->matches($settings->vat_number, $settings->tax_code);

        if ($isSeller === $isBuyer) {
            return $isSeller ? 'Fattura emessa a noi stessi.' : 'Né chi emette né chi riceve è la nostra azienda.';
        }

        if ($invoice->issuedOn->gt(BillingClock::today())) {
            return 'La data del documento è nel futuro.';
        }

        $direction = $isSeller ? Invoice::ISSUED : Invoice::RECEIVED;
        $party = $isSeller ? $invoice->buyer : $invoice->seller;
        $contact = $this->findContact($party);

        if ($contact === null) {
            // Il contatto nuovo entra subito nell'elenco: le altre fatture dello stesso caricamento lo ritrovano
            $contact = new BillingContact($this->contactAttributes($party, $direction));
            $contact->setAttribute('plan_key', 'nuovo:'.$this->contacts->count());
            $this->contacts->push($contact);
        }

        $isNew = ! $contact->exists;
        $contactKey = $isNew ? $contact->getAttribute('plan_key') : (string) $contact->id;
        $warnings = $invoice->warnings;

        if (! $invoice->isCreditNote() && array_filter($invoice->dues, fn (DueLine $due) => $due->dueOn === null) !== []) {
            $warnings[] = 'Senza data di scadenza.';
        }

        return [
            'key' => $isSeller
                ? InvoiceKey::issued($invoice->issuedOn, $invoice->isCreditNote(), $invoice->number)
                // Un contatto nuovo non ha ancora un id: la sua chiave distingue i documenti dello stesso caricamento
                : ($isNew
                    ? implode('|', [$contactKey, $invoice->issuedOn->toDateString(), $invoice->isCreditNote() ? 'nc' : 'fattura', InvoiceKey::normalizeNumber($invoice->number)])
                    : InvoiceKey::received($contact->id, $invoice->issuedOn, $invoice->isCreditNote(), $invoice->number)),
            'isCreditNote' => $invoice->isCreditNote(),
            'contactId' => $isNew ? null : $contact->id,
            'contactKey' => $contactKey,
            'newContact' => $isNew ? Arr::except($contact->getAttributes(), 'plan_key') : null,
            'counterparty' => $contact->name,
            'warnings' => $warnings,
            'data' => [
                'direction' => $direction,
                'documentType' => $invoice->documentType,
                'number' => $invoice->number,
                'issuedOn' => $invoice->issuedOn->toDateString(),
                'totalCents' => $invoice->totalCents,
                'payableCents' => $invoice->payableCents,
                'dues' => array_map(fn (DueLine $due) => [$due->amountCents, $due->dueOn?->toDateString()], $invoice->dues),
                'taxableCents' => $invoice->taxableCents,
                'vatCents' => $invoice->vatCents,
                'withholdingCents' => $invoice->withholdingCents,
                'vatCode' => $invoice->vatCode,
                'splitPayment' => $invoice->splitPayment,
                'description' => $invoice->description,
                'source' => Invoice::SOURCE_XML,
                'sourceFile' => mb_substr($file, -255),
                'creditedNumber' => $invoice->creditedNumber,
                'creditedDate' => $invoice->creditedDate?->toDateString(),
            ],
        ];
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
        return $this->contacts->first(fn (BillingContact $contact) => blank($contact->vat_number) && blank($contact->tax_code)
            && mb_strtolower(trim($contact->name)) === mb_strtolower(trim($party->name)));
    }

    /** @return array<string, mixed> */
    private function contactAttributes(ParsedParty $party, string $direction): array
    {
        return [
            'name' => $party->name,
            'role' => $direction === Invoice::ISSUED ? 'cliente' : 'fornitore',
            'vat_number' => $party->vatNumber,
            'tax_code' => $party->taxCode === null ? null : mb_substr($party->taxCode, 0, 30),
            'address' => $party->address,
            'postal_code' => $party->postalCode,
            'city' => $party->city,
            'province' => $party->province,
            'country' => $party->country,
            'sdi_code' => $direction === Invoice::ISSUED ? $party->sdiCode : null,
            'pec' => $direction === Invoice::ISSUED ? $party->pec : null,
            'phone' => $party->phone,
        ];
    }

    /**
     * @param  list<string>  $keys
     * @return array<string, Invoice>
     */
    private function existingInvoices(array $keys): array
    {
        return collect($keys)
            ->chunk(500)
            ->flatMap(fn (Collection $chunk) => Invoice::query()->whereIn('dedupe_key', $chunk->values())->get())
            ->keyBy('dedupe_key')
            ->all();
    }
}

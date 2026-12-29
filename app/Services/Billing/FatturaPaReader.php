<?php

namespace App\Services\Billing;

use App\Domain\Billing\Cents;
use App\Domain\Billing\DueLine;
use App\Models\Invoice;
use App\Support\Billing\TaxIds;
use Carbon\CarbonImmutable;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Str;

/**
 * Legge l'XML FatturaPA. Un file può contenere più fatture (lotto) con le stesse parti.
 *
 * I tag si cercano senza prefisso: ogni gestionale usa il suo (p:, ns2:, nessuno).
 */
final class FatturaPaReader
{
    /**
     * @return list<ParsedInvoice>|null null se l'XML non è una fattura (metadati, notifiche)
     */
    public function read(string $xml): ?array
    {
        $root = $this->load($xml);

        if ($root->localName === 'FatturaElettronicaSemplificata') {
            throw new BillingException('Fattura semplificata: va registrata a mano.');
        }

        if ($root->localName !== 'FatturaElettronica') {
            return null;
        }

        $header = $this->child($root, 'FatturaElettronicaHeader') ?? throw new BillingException('Intestazione della fattura mancante.');
        $transmission = $this->child($header, 'DatiTrasmissione');
        $seller = $this->party($this->child($header, 'CedentePrestatore'));
        $buyer = $this->party(
            $this->child($header, 'CessionarioCommittente'),
            $transmission === null ? null : $this->text($transmission, 'CodiceDestinatario'),
            $transmission === null ? null : $this->text($transmission, 'PECDestinatario'),
        );

        $invoices = array_map(
            fn (DOMElement $body) => $this->body($body, $seller, $buyer),
            $this->children($root, 'FatturaElettronicaBody'),
        );

        return $invoices === [] ? throw new BillingException('Il file non contiene fatture.') : $invoices;
    }

    private function load(string $xml): DOMElement
    {
        // Le fatture non hanno mai un DOCTYPE: chi lo mette vuole far leggere altri file o saturare la memoria
        if (stripos($xml, '<!DOCTYPE') !== false) {
            throw new BillingException('XML non ammesso: contiene una dichiarazione DOCTYPE.');
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $document = new DOMDocument;
            $loaded = $xml !== '' && $document->loadXML($xml, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        // Il secondo controllo copre le codifiche in cui la ricerca nel testo non trova la parola
        if (! $loaded || $document->doctype !== null || $document->documentElement === null) {
            throw new BillingException('XML illeggibile.');
        }

        return $document->documentElement;
    }

    private function party(?DOMElement $element, ?string $sdiCode = null, ?string $pec = null): ParsedParty
    {
        $registry = $element === null ? null : $this->child($element, 'DatiAnagrafici');

        if ($registry === null) {
            throw new BillingException('Dati del cedente o del cliente mancanti.');
        }

        $name = $this->text($registry, 'Anagrafica/Denominazione')
            ?? trim($this->text($registry, 'Anagrafica/Nome').' '.$this->text($registry, 'Anagrafica/Cognome'));
        [$address, $streetNumber] = $this->street((string) $this->text($element, 'Sede/Indirizzo'), $this->text($element, 'Sede/NumeroCivico'));
        $country = strtoupper($this->text($registry, 'IdFiscaleIVA/IdPaese') ?? $this->text($element, 'Sede/Nazione') ?? 'IT');
        $vatNumber = TaxIds::vat($this->text($registry, 'IdFiscaleIVA/IdCodice'));
        $province = $this->text($element, 'Sede/Provincia');
        // Codici fittizi: "0000000" indica che il cliente ha comunicato solo la PEC o nulla
        $sdiCode = in_array($sdiCode, [null, '0000000', 'XXXXXXX'], true) ? null : Str::limit($sdiCode, 7, '');

        return new ParsedParty(
            name: Str::limit($name !== '' ? $name : 'Senza nome', 250, ''),
            vatNumber: $vatNumber === null ? null : Str::limit($vatNumber, 30, ''),
            taxCode: TaxIds::taxCode($this->text($registry, 'CodiceFiscale')),
            address: $address === '' ? null : Str::limit($address, 250, ''),
            streetNumber: $streetNumber === null ? null : Str::limit($streetNumber, 20, ''),
            postalCode: Str::limit((string) $this->text($element, 'Sede/CAP'), 10, '') ?: null,
            city: $this->text($element, 'Sede/Comune'),
            province: $province !== null && preg_match('/^[A-Za-z]{2}$/', $province) ? strtoupper($province) : null,
            country: preg_match('/^[A-Z]{2}$/', $country) ? $country : 'IT',
            phone: Str::limit((string) $this->text($element, 'Contatti/Telefono'), 50, '') ?: null,
            sdiCode: $sdiCode,
            pec: $pec,
        );
    }

    /**
     * Molti gestionali scrivono il civico in coda alla via: qui si separa.
     *
     * @return array{string, ?string}
     */
    private function street(string $address, ?string $streetNumber): array
    {
        if ($streetNumber !== null || preg_match('/^(.*[^\d\s,.])[\s,]+(?:n\.?\s*|n°\s*|snc\s*)?(\d+(?:\s?[\/-]?\s?[A-Za-z])?(?:\/\d+)?)$/iu', trim($address), $parts) !== 1) {
            return [trim($address), $streetNumber];
        }

        return [trim($parts[1]), (string) preg_replace('/\s/', '', $parts[2])];
    }

    private function body(DOMElement $body, ParsedParty $seller, ParsedParty $buyer): ParsedInvoice
    {
        $general = $this->child($body, 'DatiGenerali');
        $document = $general === null ? null : $this->child($general, 'DatiGeneraliDocumento');

        if ($document === null) {
            throw new BillingException('Dati generali della fattura mancanti.');
        }

        $type = strtoupper($this->text($document, 'TipoDocumento') ?? '');
        $number = $this->text($document, 'Numero') ?? throw new BillingException('Numero della fattura mancante.');
        $issuedOn = $this->date($this->text($document, 'Data')) ?? throw new BillingException("Fattura {$number}: data mancante o non valida.");
        $currency = strtoupper($this->text($document, 'Divisa') ?? 'EUR');

        if ($currency !== 'EUR') {
            throw new BillingException("Fattura {$number}: valuta {$currency} non gestita.");
        }

        $isNote = $type === Invoice::CREDIT_NOTE_TYPE;
        $taxable = $vat = $splitVat = $rounding = 0;
        $codes = [];

        foreach ($this->children($body, 'DatiBeniServizi/DatiRiepilogo') as $summary) {
            $rowVat = $this->cents($summary, 'Imposta') ?? 0;
            $taxable += $this->cents($summary, 'ImponibileImporto') ?? 0;
            $vat += $rowVat;
            $rounding += $this->cents($summary, 'Arrotondamento') ?? 0;
            $splitVat += strtoupper($this->text($summary, 'EsigibilitaIVA') ?? '') === 'S' ? $rowVat : 0;
            $codes[] = $this->vatCode($summary);
        }

        $total = $this->cents($document, 'ImportoTotaleDocumento')
            ?? $taxable + $vat + $rounding + ($this->cents($document, 'Arrotondamento') ?? 0);
        $withholding = array_sum(array_map(
            fn (DOMElement $row) => $this->cents($row, 'ImportoRitenuta') ?? 0,
            $this->children($document, 'DatiRitenuta'),
        ));

        // Alcuni gestionali scrivono le note di credito con il segno meno: qui gli importi sono sempre positivi
        if ($isNote) {
            [$taxable, $vat, $splitVat, $total, $withholding] = array_map(abs(...), [$taxable, $vat, $splitVat, $total, $withholding]);
        }

        $payable = $total - $splitVat - $withholding;

        if ($total < 0 || $payable < 0) {
            throw new BillingException("Fattura {$number}: importo negativo, va registrata a mano.");
        }

        $dues = $isNote ? [] : $this->dues($body, $payable);
        $credited = $isNote ? $this->children($general, 'DatiFattureCollegate') : [];

        $codes = array_values(array_unique($codes));

        return new ParsedInvoice(
            documentType: $type,
            number: Str::limit($number, 50, ''),
            issuedOn: $issuedOn,
            seller: $seller,
            buyer: $buyer,
            taxableCents: $taxable,
            vatCents: $vat,
            totalCents: $total,
            withholdingCents: $withholding,
            payableCents: $payable,
            vatCode: count($codes) === 1 ? $codes[0] : null,
            splitPayment: $splitVat > 0,
            description: $this->description($body, $document),
            dues: $dues,
            creditedNumber: $credited === [] ? null : (Str::limit((string) $this->text($credited[0], 'IdDocumento'), 50, '') ?: null),
            creditedDate: $credited === [] ? null : $this->date($this->text($credited[0], 'Data')),
        );
    }

    /** @return list<DueLine> */
    private function dues(DOMElement $body, int $payable): array
    {
        if ($payable === 0) {
            return [];
        }

        $dues = [];

        foreach ($this->children($body, 'DatiPagamento/DettaglioPagamento') as $payment) {
            $amount = $this->cents($payment, 'ImportoPagamento') ?? 0;

            if ($amount > 0) {
                $dues[] = new DueLine($amount, $this->paymentDate($payment));
            }
        }

        if ($dues === []) {
            return [new DueLine($payable)];
        }

        $sum = array_sum(array_map(fn (DueLine $due) => $due->amountCents, $dues));

        if ($sum === $payable) {
            return $dues;
        }

        // Stesso pagamento ripetuto per ogni IBAN del fornitore: è una rata sola
        $sameDue = array_filter($dues, fn (DueLine $due) => $due->amountCents === $payable && $due->dueOn?->toDateString() === $dues[0]->dueOn?->toDateString());

        if (count($sameDue) === count($dues)) {
            return [$dues[0]];
        }

        // La differenza va sull'ultima rata; se non basta resta una rata sola, all'ultima data
        $last = array_pop($dues);
        $lastAmount = $last->amountCents + $payable - $sum;

        return $lastAmount > 0 ? [...$dues, new DueLine($lastAmount, $last->dueOn)] : [new DueLine($payable, $last->dueOn)];
    }

    private function paymentDate(DOMElement $payment): ?CarbonImmutable
    {
        $date = $this->date($this->text($payment, 'DataScadenzaPagamento'));

        if ($date !== null) {
            return $date;
        }

        $start = $this->date($this->text($payment, 'DataRiferimentoTerminiPagamento'));
        $days = $this->text($payment, 'GiorniTerminiPagamento');

        return $start !== null && $days !== null && ctype_digit($days) && strlen($days) <= 3 ? $start->addDays((int) $days) : null;
    }

    private function vatCode(DOMElement $summary): string
    {
        $nature = $this->text($summary, 'Natura');

        if ($nature !== null) {
            return Str::limit(strtoupper($nature), 10, '');
        }

        // "22.00" e "22" sono la stessa aliquota
        return (string) (float) ($this->text($summary, 'AliquotaIVA') ?? '0');
    }

    private function description(DOMElement $body, DOMElement $document): ?string
    {
        $lines = array_map(fn (DOMElement $cause) => trim($cause->textContent), $this->children($document, 'Causale'));

        if (array_filter($lines) === []) {
            $lines = array_map(fn (DOMElement $line) => (string) $this->text($line, 'Descrizione'), $this->children($body, 'DatiBeniServizi/DettaglioLinee'));
        }

        $text = trim(implode(' ', array_filter($lines)));

        return $text === '' ? null : Str::limit($text, 1000);
    }

    private function cents(DOMElement $element, string $path): ?int
    {
        $value = $this->text($element, $path);

        if ($value === null) {
            return null;
        }

        return Cents::tryFrom($value) ?? throw new BillingException("Importo non valido nel campo {$path}: ".Str::limit($value, 30));
    }

    private function date(?string $value): ?CarbonImmutable
    {
        // Alcuni gestionali aggiungono il fuso orario: 2026-03-01+01:00
        if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $value, $parts) !== 1 || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::parse(substr($value, 0, 10));
    }

    private function text(DOMElement $element, string $path): ?string
    {
        $value = trim(($this->children($element, $path)[0] ?? null)?->textContent ?? '');

        return $value === '' ? null : $value;
    }

    private function child(DOMElement $element, string $name): ?DOMElement
    {
        return $this->children($element, $name)[0] ?? null;
    }

    /** @return list<DOMElement> */
    private function children(DOMElement $element, string $path): array
    {
        $current = [$element];

        foreach (explode('/', $path) as $name) {
            $next = [];

            foreach ($current as $parent) {
                foreach ($parent->childNodes as $node) {
                    if ($node instanceof DOMElement && $node->localName === $name) {
                        $next[] = $node;
                    }
                }
            }

            $current = $next;
        }

        return $current;
    }
}

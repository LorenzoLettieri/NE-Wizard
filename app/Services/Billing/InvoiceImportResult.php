<?php

namespace App\Services\Billing;

/**
 * Esito di un'importazione di fatture elettroniche.
 */
final class InvoiceImportResult
{
    public int $received = 0;

    public int $issued = 0;

    public int $duplicates = 0;

    public int $newContacts = 0;

    /** Fatture emesse a rate, registrate con l'ultima scadenza */
    public int $installments = 0;

    /** Fatture di altre aziende */
    public int $others = 0;

    /** Incassi della banca abbinati alle fatture appena importate */
    public int $settled = 0;

    /** Nome della nostra azienda, se l'abbiamo ricavato ora dalle fatture */
    public ?string $company = null;

    /** @param  list<string>  $unread  file o fatture non importati, con il motivo */
    public function __construct(public array $unread = []) {}

    public function isComplete(): bool
    {
        return $this->unread === [] && $this->others === 0;
    }

    public function message(): string
    {
        return implode("\n", array_filter([
            $this->settled > 0 ? "Incassi della banca abbinati alle fatture: {$this->settled}." : null,
            "Ricevute importate: {$this->received}. Emesse importate: {$this->issued}. Già presenti: {$this->duplicates}. Nuovi contatti in rubrica: {$this->newContacts}.",
            $this->company !== null ? "Ho compilato «Dati azienda» con {$this->company}: controllali." : null,
            $this->installments > 0 ? "Fatture emesse a rate: {$this->installments}. Uso l'ultima scadenza per tutto l'importo." : null,
            $this->others > 0 ? "Saltate perché non riguardano la tua partita IVA: {$this->others}." : null,
            $this->unread !== [] ? 'Non lette: '.implode(', ', $this->unread) : null,
        ]));
    }
}

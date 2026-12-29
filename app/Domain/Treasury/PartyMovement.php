<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Un bonifico ricevuto da un cliente o fatto a un fornitore, con il nome già riconosciuto.
 */
final readonly class PartyMovement
{
    /**
     * @param  list<string>  $invoices  numeri delle fatture pagate, o citate nella causale
     * @param  list<int>  $days  giorni tra la data di ogni fattura pagata e il bonifico
     * @param  list<int>  $estimatedDays  come sopra, ma con la data della fattura ricavata dai numeri vicini
     */
    public function __construct(
        public string $name,
        public CarbonImmutable $on,
        /** Sempre positivo */
        public int $cents,
        public string $description = '',
        /** Disposto ma non ancora uscito dal conto: si mostra, non si somma */
        public bool $isPending = false,
        /** Ricevuta precedente ai movimenti caricati: non si può controllare in banca */
        public bool $isUnverified = false,
        public array $invoices = [],
        public array $days = [],
        public array $estimatedDays = [],
        public ?int $transferId = null,
    ) {}
}

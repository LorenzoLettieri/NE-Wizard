<?php

namespace App\Services\Treasury;

use App\Domain\Treasury\StatementColumns;

/**
 * Scelte dell'utente per un estratto conto.
 */
final readonly class StatementImportOptions
{
    /** @param  list<int>  $forced  righe già presenti da importare comunque */
    public function __construct(
        public int $accountId,
        /** Colonne indicate a mano; null = riconosciute dall'intestazione */
        public ?StatementColumns $columns = null,
        /** Per i file senza segno: true = tutte uscite, false = tutte entrate */
        public ?bool $allOutgoing = null,
        public array $forced = [],
        /** Saldo finale scritto a mano quando il file non lo contiene */
        public ?int $closingCents = null,
    ) {}
}

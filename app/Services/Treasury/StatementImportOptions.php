<?php

namespace App\Services\Treasury;

/**
 * Scelte dell'utente per un estratto conto. Le righe si indicano con la loro posizione nel file.
 */
final readonly class StatementImportOptions
{
    /**
     * @param  list<int>  $skipped  righe da non importare
     * @param  list<int>  $flipped  righe di cui scambiare dare e avere
     * @param  array<int, string>  $links  riga => collegamento, come in TransactionMatching
     */
    public function __construct(
        public int $accountId,
        public array $skipped = [],
        public array $flipped = [],
        public array $links = [],
        /** Saldo con cui aggiornare la giacenza; null = resta com'è */
        public ?int $balanceCents = null,
        /** Aggiunge in rubrica i nomi trovati nei documenti della banca */
        public bool $addContacts = false,
    ) {}
}

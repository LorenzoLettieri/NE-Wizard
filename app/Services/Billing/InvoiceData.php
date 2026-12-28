<?php

namespace App\Services\Billing;

use App\Domain\Billing\DueLine;
use App\Models\Invoice;
use Carbon\CarbonImmutable;

/**
 * Dati di una fattura da scrivere, uguali per il form e per le importazioni. Importi in centesimi.
 */
final readonly class InvoiceData
{
    /** @param  list<DueLine>  $dues */
    public function __construct(
        public string $direction,
        public string $documentType,
        public string $number,
        public CarbonImmutable $issuedOn,
        public int $contactId,
        public int $totalCents,
        public int $payableCents,
        public array $dues = [],
        public ?int $taxableCents = null,
        public ?int $vatCents = null,
        public int $withholdingCents = 0,
        public ?string $vatCode = null,
        public bool $splitPayment = false,
        public ?string $description = null,
        public string $source = Invoice::SOURCE_MANUAL,
        public ?string $sourceFile = null,
        public ?string $creditedNumber = null,
        public ?CarbonImmutable $creditedDate = null,
        /** Fattura scelta dall'utente: ha la precedenza sulla ricerca per numero */
        public ?int $creditedInvoiceId = null,
    ) {}

    public function isCreditNote(): bool
    {
        return $this->documentType === Invoice::CREDIT_NOTE_TYPE;
    }
}

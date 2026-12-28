<?php

namespace App\Services\Billing;

use App\Domain\Billing\DueLine;
use App\Models\Invoice;
use Carbon\CarbonImmutable;

/**
 * Documento letto da un XML FatturaPA, prima di sapere se è emesso o ricevuto. Importi in centesimi.
 */
final readonly class ParsedInvoice
{
    /**
     * @param  list<DueLine>  $dues
     * @param  list<string>  $warnings
     */
    public function __construct(
        public string $documentType,
        public string $number,
        public CarbonImmutable $issuedOn,
        public ParsedParty $seller,
        public ParsedParty $buyer,
        public int $taxableCents,
        public int $vatCents,
        public int $totalCents,
        public int $withholdingCents,
        public int $payableCents,
        public ?string $vatCode,
        public bool $splitPayment,
        public ?string $description,
        public array $dues,
        public ?string $creditedNumber,
        public ?CarbonImmutable $creditedDate,
        public array $warnings,
    ) {}

    public function isCreditNote(): bool
    {
        return $this->documentType === Invoice::CREDIT_NOTE_TYPE;
    }
}

<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Rata ancora da saldare, con ciò che serve a riconoscerla in un movimento.
 */
final readonly class OpenDue
{
    /** Nome normalizzato una volta sola: si confronta con centinaia di movimenti */
    public string $normalizedName;

    public function __construct(
        public int $id,
        public int $invoiceId,
        public string $number,
        public CarbonImmutable $issuedOn,
        public int $residualCents,
        public int $contactId,
        public string $contactName,
    ) {
        $this->normalizedName = PartyName::normalize($contactName);
    }
}

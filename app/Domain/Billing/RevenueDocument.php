<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Fattura emessa vista dal report. Le note di credito hanno importi negativi.
 */
final readonly class RevenueDocument
{
    public function __construct(
        public string $number,
        public CarbonImmutable $issuedOn,
        public int $clientId,
        public string $clientName,
        /** Null per i dati storici di cui si conosce solo il totale */
        public ?int $taxableCents,
        public int $vatCents,
        public int $totalCents,
    ) {}
}

<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Fattura emessa vista dal riepilogo dell'anno. Le note di credito hanno importi negativi.
 */
final readonly class RevenueDocument
{
    public function __construct(
        public string $number,
        public CarbonImmutable $issuedOn,
        public int $taxableCents,
        public int $vatCents,
        public int $totalCents,
        public bool $isCreditNote = false,
    ) {}
}

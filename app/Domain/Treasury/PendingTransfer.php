<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Bonifico disposto e non ancora trovato tra i movimenti.
 */
final readonly class PendingTransfer
{
    public function __construct(
        public int $id,
        public CarbonImmutable $orderedOn,
        public int $cents,
        public string $beneficiary,
    ) {}
}

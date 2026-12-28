<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Un movimento visto dalle analisi: data, importo con segno e categoria di spesa.
 */
final readonly class CashMovement
{
    public function __construct(
        public CarbonImmutable $on,
        public int $cents,
        public ?string $category = null,
        public bool $isFixedCost = false,
    ) {}
}

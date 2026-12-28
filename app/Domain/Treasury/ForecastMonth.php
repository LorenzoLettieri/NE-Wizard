<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Un mese della previsione. I saldi sono null finché non si conosce quello del conto.
 */
final readonly class ForecastMonth
{
    /** @param  list<array{entry: ForecastEntry, balance: ?int}>  $rows  in ordine di data */
    public function __construct(
        public CarbonImmutable $month,
        public ?int $openingCents,
        public ?int $closingCents,
        public int $incomeCents,
        public int $expenseCents,
        public array $rows,
    ) {}
}

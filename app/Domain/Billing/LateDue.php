<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Una fattura emessa non pagata alla scadenza.
 */
final readonly class LateDue
{
    public function __construct(
        public string $number,
        public string $client,
        public int $cents,
        public CarbonImmutable $dueOn,
        /** Giorno dell'incasso secondo la banca, null se il cliente non ha ancora pagato */
        public ?CarbonImmutable $paidOn = null,
    ) {}

    /** Ultimo giorno di ritardo da contare */
    public function until(CarbonImmutable $today): CarbonImmutable
    {
        return $this->paidOn ?? $today;
    }
}

<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Tassi di mora nel tempo, in punti base (10,40% = 1040).
 */
final readonly class LateInterestRates
{
    private const VALID_MONTHS = 6;

    /** @var array<string, int>  data di inizio => punti base, dal più vecchio */
    private array $rates;

    /** @param  array<string, int>  $rates */
    public function __construct(array $rates)
    {
        ksort($rates);
        $this->rates = $rates;
    }

    public function on(CarbonImmutable $day): ?int
    {
        $found = null;

        foreach ($this->rates as $from => $rate) {
            if ($from > $day->toDateString()) {
                break;
            }

            $found = $rate;
        }

        return $found;
    }

    /** @return list<CarbonImmutable> */
    public function changes(): array
    {
        return array_map(fn (string $day) => CarbonImmutable::parse($day), array_keys($this->rates));
    }

    /** Il tasso cambia a gennaio e a luglio: dopo sei mesi l'ultimo inserito va controllato */
    public function isOutdated(CarbonImmutable $today): bool
    {
        $last = array_key_last($this->rates);

        return $last !== null && CarbonImmutable::parse($last)->addMonths(self::VALID_MONTHS)->lte($today);
    }
}

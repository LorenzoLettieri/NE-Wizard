<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Voce ricorrente con i mesi in cui non va contata, perché saltati o già pagati.
 */
final readonly class RecurringItem
{
    /** @param  list<string>  $settledMonths  Y-m */
    public function __construct(
        public int $id,
        public string $name,
        public int $cents,
        public int $dayOfMonth,
        public CarbonImmutable $activeFrom,
        public ?CarbonImmutable $activeUntil = null,
        public array $settledMonths = [],
    ) {}

    /** L'uscita prevista in un mese, o null se quel mese non c'è */
    public function entryFor(CarbonImmutable $month): ?ForecastEntry
    {
        $key = $month->format('Y-m');

        if ($key < $this->activeFrom->format('Y-m')
            || ($this->activeUntil !== null && $key > $this->activeUntil->format('Y-m'))
            || in_array($key, $this->settledMonths, true)) {
            return null;
        }

        $day = min(max($this->dayOfMonth, 1), $month->daysInMonth);

        return new ForecastEntry(ForecastEntry::RECURRING, $this->id, $this->name, -$this->cents, $month->startOfMonth()->addDays($day - 1));
    }
}

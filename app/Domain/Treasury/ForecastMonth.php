<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Un mese della previsione.
 */
final readonly class ForecastMonth
{
    /** @param  list<array{entry: ForecastEntry, balance: int}>  $rows  in ordine di data */
    public function __construct(
        public CarbonImmutable $month,
        public int $openingCents,
        public int $closingCents,
        public int $incomeCents,
        public int $expenseCents,
        public array $rows,
    ) {}

    /** @return array{int, ?CarbonImmutable}  punto più basso del mese e giorno in cui ci si arriva; senza giorno è il saldo iniziale */
    public function lowest(): array
    {
        $lowest = [$this->openingCents, null];

        foreach ($this->rows as $row) {
            $lowest = $row['balance'] < $lowest[0] ? [$row['balance'], $row['entry']->on] : $lowest;
        }

        return $lowest;
    }

    /** Primo giorno sotto zero, null se il mese parte già in rosso o non ci va mai */
    public function negativeFrom(): ?CarbonImmutable
    {
        if ($this->openingCents < 0) {
            return null;
        }

        foreach ($this->rows as $row) {
            if ($row['balance'] < 0) {
                return $row['entry']->on;
            }
        }

        return null;
    }
}

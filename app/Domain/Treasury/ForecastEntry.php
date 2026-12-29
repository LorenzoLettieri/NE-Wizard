<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Un'entrata o un'uscita prevista.
 */
final readonly class ForecastEntry
{
    public function __construct(
        public string $label,
        /** Con segno: positivo in entrata */
        public int $cents,
        /** Vuota solo per le fatture di cui non si conosce la scadenza */
        public ?CarbonImmutable $on,
    ) {}

    public function onOrAfter(CarbonImmutable $day): self
    {
        return $this->on !== null && $this->on->lt($day) ? new self($this->label, $this->cents, $day) : $this;
    }
}

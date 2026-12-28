<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Un'entrata o un'uscita prevista.
 */
final readonly class ForecastEntry
{
    public const DUE = 'rata';

    public const RECURRING = 'ricorrente';

    public const PLANNED = 'presunta';

    public const TRANSFER = 'bonifico';

    public function __construct(
        public string $kind,
        /** Record da cui nasce: insieme al tipo identifica la riga nella pagina */
        public int $sourceId,
        public string $label,
        /** Con segno: positivo in entrata */
        public int $cents,
        /** Vuota solo per le rate di cui non si conosce la scadenza */
        public ?CarbonImmutable $on,
    ) {}

    public function onOrAfter(CarbonImmutable $day): self
    {
        return $this->on !== null && $this->on->lt($day)
            ? new self($this->kind, $this->sourceId, $this->label, $this->cents, $day)
            : $this;
    }
}

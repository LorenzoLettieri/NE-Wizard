<?php

namespace App\Domain\Treasury;

/**
 * Un movimento letto dal file, prima di essere salvato.
 */
final readonly class StatementLine
{
    public function __construct(
        /** Y-m-d */
        public string $bookedOn,
        public string $description,
        /** Con segno: positivo in entrata */
        public int $cents,
        /** Saldo progressivo scritto accanto al movimento, se il file lo riporta */
        public ?int $balanceCents = null,
    ) {}

    public function withCents(int $cents): self
    {
        return new self($this->bookedOn, $this->description, $cents, $this->balanceCents);
    }
}

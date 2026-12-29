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
        /** Data di chiusura dell'estratto conto da cui viene, quando un PDF ne contiene più di uno */
        public ?string $section = null,
    ) {}

    public function withCents(int $cents): self
    {
        return new self($this->bookedOn, $this->description, $cents, $this->balanceCents, $this->section);
    }
}

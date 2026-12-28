<?php

namespace App\Domain\Treasury;

/**
 * Estratto conto letto dal file, con i saldi quando ci sono.
 */
final readonly class ParsedStatement
{
    /** @param  list<StatementLine>  $lines */
    public function __construct(
        public array $lines,
        public ?int $openingCents = null,
        public ?int $closingCents = null,
        /** Y-m-d */
        public ?string $closingOn = null,
        /** Tutti gli importi sono positivi e il file non dice se sono entrate o uscite */
        public bool $signsUnknown = false,
    ) {}

    /** Quanto manca perché saldo iniziale più movimenti dia il saldo finale. Null se manca un saldo */
    public function differenceCents(): ?int
    {
        if ($this->openingCents === null || $this->closingCents === null) {
            return null;
        }

        return $this->closingCents - $this->openingCents - array_sum(array_map(fn (StatementLine $line) => $line->cents, $this->lines));
    }

    public function periodFrom(): ?string
    {
        return $this->lines === [] ? null : min(array_map(fn (StatementLine $line) => $line->bookedOn, $this->lines));
    }

    public function periodTo(): ?string
    {
        return $this->lines === [] ? null : max(array_map(fn (StatementLine $line) => $line->bookedOn, $this->lines));
    }

    /** Il segno scelto dall'utente per un file che non lo indica */
    public function asOutgoing(bool $outgoing): self
    {
        return new self(
            array_map(fn (StatementLine $line) => $line->withCents(abs($line->cents) * ($outgoing ? -1 : 1)), $this->lines),
            $this->openingCents,
            $this->closingCents,
            $this->closingOn,
        );
    }
}

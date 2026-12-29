<?php

namespace App\Domain\Treasury;

/**
 * Estratto conto letto dal file, con i saldi quando ci sono.
 */
final readonly class ParsedStatement
{
    /**
     * @param  list<StatementLine>  $lines
     * @param  list<StatementSection>  $sections  solo per i PDF con gli estratti conto della banca, in ordine di data
     * @param  list<string>  $partialMonths  Y-m di cui il PDF contiene solo i singoli bonifici
     * @param  list<DetectedContact>  $contacts
     */
    public function __construct(
        public array $lines,
        public ?int $openingCents = null,
        public ?int $closingCents = null,
        /** Y-m-d */
        public ?string $closingOn = null,
        /** Tutti gli importi sono positivi e il file non dice se sono entrate o uscite */
        public bool $signsUnknown = false,
        public array $sections = [],
        public array $partialMonths = [],
        public array $contacts = [],
    ) {}

    /** Quanto manca perché saldo iniziale più movimenti dia il saldo finale. Null se manca un saldo */
    public function differenceCents(): ?int
    {
        if ($this->openingCents === null || $this->closingCents === null) {
            return null;
        }

        return $this->closingCents - $this->openingCents - array_sum(array_map(fn (StatementLine $line) => $line->cents, $this->lines));
    }

    /** @return list<string>  date di chiusura degli estratti conto in cui saldi e movimenti non coincidono */
    public function unbalancedSections(): array
    {
        $totals = [];

        foreach ($this->lines as $line) {
            if ($line->section !== null) {
                $totals[$line->section] = ($totals[$line->section] ?? 0) + $line->cents;
            }
        }

        $wrong = array_filter($this->sections, fn (StatementSection $section) => $section->openingCents === null || $section->closingCents === null
            || $section->openingCents + ($totals[$section->closingOn] ?? 0) !== $section->closingCents);

        return array_map(fn (StatementSection $section) => $section->closingOn, array_values($wrong));
    }

    /** @return list<string>  date di chiusura degli estratti conto che non continuano dal precedente: in mezzo ne manca uno */
    public function sectionsAfterGap(): array
    {
        $gaps = [];

        foreach (array_slice($this->sections, 1) as $index => $section) {
            if ($section->openingCents !== $this->sections[$index]->closingCents) {
                $gaps[] = $section->closingOn;
            }
        }

        return $gaps;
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
        return $this->withLines(array_map(fn (StatementLine $line) => $line->withCents(abs($line->cents) * ($outgoing ? -1 : 1)), $this->lines), false);
    }

    /** @param  list<int>  $positions  movimenti di cui il file è stato letto con il segno sbagliato */
    public function withFlipped(array $positions): self
    {
        $lines = [];

        foreach ($this->lines as $position => $line) {
            $lines[] = in_array($position, $positions, true) ? $line->withCents(-$line->cents) : $line;
        }

        return $this->withLines($lines, $this->signsUnknown);
    }

    /** @param  list<StatementLine>  $lines */
    private function withLines(array $lines, bool $signsUnknown): self
    {
        return new self($lines, $this->openingCents, $this->closingCents, $this->closingOn, $signsUnknown, $this->sections, $this->partialMonths, $this->contacts);
    }
}

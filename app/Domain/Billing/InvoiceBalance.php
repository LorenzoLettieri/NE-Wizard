<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Residuo e stato di una fattura, ricavati dalle rate: non vengono mai salvati.
 */
final readonly class InvoiceBalance
{
    public const OPEN = 'da_incassare';

    public const PARTIAL = 'parziale';

    public const SETTLED = 'incassata';

    /** @param  list<DueLine>  $dues */
    public function __construct(private array $dues, private CarbonImmutable $today) {}

    public function residualCents(): int
    {
        return array_sum(array_map(fn (DueLine $due) => $due->residualCents(), $this->dues));
    }

    public function paidCents(): int
    {
        return array_sum(array_map(fn (DueLine $due) => $due->paidCents, $this->dues));
    }

    public function overdueCents(): int
    {
        return array_sum(array_map(
            fn (DueLine $due) => $due->isOverdue($this->today) ? $due->residualCents() : 0,
            $this->dues,
        ));
    }

    public function status(): string
    {
        return match (true) {
            $this->residualCents() === 0 => self::SETTLED,
            $this->paidCents() > 0 => self::PARTIAL,
            default => self::OPEN,
        };
    }

    public function isOverdue(): bool
    {
        return $this->overdueCents() > 0;
    }

    /** Giorni di ritardo della rata scaduta da più tempo */
    public function daysLate(): int
    {
        return max([0, ...array_map(fn (DueLine $due) => $due->daysLate($this->today), $this->dues)]);
    }

    /** Prima scadenza ancora da saldare */
    public function nextDueOn(): ?CarbonImmutable
    {
        $dates = array_filter(array_map(
            fn (DueLine $due) => $due->residualCents() > 0 ? $due->dueOn : null,
            $this->dues,
        ));

        usort($dates, fn (CarbonImmutable $a, CarbonImmutable $b) => $a <=> $b);

        return $dates[0] ?? null;
    }

    /** Etichetta dello stato: le fatture ricevute si pagano, quelle emesse si incassano */
    public static function label(string $status, bool $received = false): string
    {
        return match ($status) {
            self::OPEN => $received ? 'Da pagare' : 'Da incassare',
            self::PARTIAL => 'Parziale',
            self::SETTLED => $received ? 'Pagata' : 'Incassata',
            default => $status,
        };
    }
}

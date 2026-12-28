<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Costo dei ritardi di un anno: valore perso per l'inflazione e interessi di mora che si possono chiedere.
 *
 * Si conta dal giorno dopo la scadenza al giorno del pagamento, sul residuo di ogni giorno.
 * Le due cifre non si sommano: la prima è una perdita, la seconda un credito verso il cliente.
 */
final readonly class LateCost
{
    /** Rimborso forfettario previsto dal d.lgs. 231/2002, una volta per fattura */
    public const FLAT_CENTS = 4000;

    /** Punti base in un intero, per i giorni dell'anno */
    private const DIVISOR = 10000 * 365;

    /** @var list<array{invoiceId: int, number: string, client: string, dueOn: CarbonImmutable, days: int, isPaid: bool, inflationCents: ?int, interestCents: ?int, flatCents: int}> */
    public array $rows;

    /** Rate scadute nell'anno ed escluse perché un pagamento non ha la data */
    public int $undatedCount;

    /**
     * @param  list<LateDue>  $dues
     * @param  ?int  $inflationRate  punti base, null se non ancora inserita
     */
    public function __construct(array $dues, private LateInterestRates $rates, private ?int $inflationRate, int $year, private CarbonImmutable $today)
    {
        $dues = array_values(array_filter($dues, fn (LateDue $due) => $due->dueOn->lt($today)));
        $dated = array_values(array_filter($dues, fn (LateDue $due) => ! $due->hasUndatedPayment()));
        $this->undatedCount = count(array_filter($dues, fn (LateDue $due) => $due->hasUndatedPayment() && $due->dueOn->addDay()->year === $year));

        // Ultimo giorno già trascorso prima dell'anno e ultimo giorno da contare
        $before = CarbonImmutable::parse(($year - 1).'-12-31');
        $end = CarbonImmutable::parse("{$year}-12-31")->min($today);
        $firstDelays = $this->firstDelays($dated);
        $rows = [];

        foreach ($dated as $due) {
            $row = $this->row($due, $due->dueOn->max($before), $end);

            if ($row === null) {
                continue;
            }

            $first = $firstDelays[$due->invoiceId] ?? null;
            $isFirst = $first !== null && $first === $due && $due->dueOn->addDay()->year === $year;
            $rows[] = $row + ['flatCents' => $isFirst ? self::FLAT_CENTS : 0];
        }

        usort($rows, fn (array $a, array $b) => [$b['days'], $a['number']] <=> [$a['days'], $b['number']]);
        $this->rows = $rows;
    }

    /** @return array{inflation: ?int, interest: int, flat: int, withoutRate: int} */
    public function totals(): array
    {
        return [
            'inflation' => $this->inflationRate === null ? null : array_sum(array_column($this->rows, 'inflationCents')),
            'interest' => array_sum(array_column($this->rows, 'interestCents')),
            'flat' => array_sum(array_column($this->rows, 'flatCents')),
            'withoutRate' => count(array_filter($this->rows, fn (array $row) => $row['interestCents'] === null)),
        ];
    }

    /**
     * Prima rata in ritardo di ogni fattura: i 40 € spettano una volta sola.
     *
     * @param  list<LateDue>  $dues
     * @return array<int, LateDue>
     */
    private function firstDelays(array $dues): array
    {
        $first = [];

        foreach ($dues as $due) {
            $isLate = $due->residualAfter($due->dueOn) > 0;

            if ($isLate && (! isset($first[$due->invoiceId]) || $due->dueOn->lt($first[$due->invoiceId]->dueOn))) {
                $first[$due->invoiceId] = $due;
            }
        }

        return $first;
    }

    /** @return array<string, mixed>|null  null se in quel periodo non c'è stato ritardo */
    private function row(LateDue $due, CarbonImmutable $after, CarbonImmutable $end): ?array
    {
        $days = 0;
        $weighted = 0;
        $interest = 0;
        $points = $this->breakpoints($due, $after, $end);

        for ($i = 1; $i < count($points); $i++) {
            $residual = $due->residualAfter($points[$i - 1]);

            if ($residual === 0) {
                break;
            }

            $length = (int) $points[$i - 1]->diffInDays($points[$i]);
            $rate = $this->rates->on($points[$i]);
            $days += $length;
            $weighted += $residual * $length;
            $interest = $rate === null || $interest === null ? null : $interest + $residual * $length * $rate;
        }

        if ($days === 0) {
            return null;
        }

        return [
            'invoiceId' => $due->invoiceId,
            'number' => $due->number,
            'client' => $due->client,
            'dueOn' => $due->dueOn,
            'days' => $days,
            'isPaid' => $due->residualAfter($this->today) === 0,
            'inflationCents' => $this->inflationRate === null ? null : (int) round($weighted * $this->inflationRate / self::DIVISOR),
            'interestCents' => $interest === null ? null : (int) round($interest / self::DIVISOR),
        ];
    }

    /**
     * Giorni in cui cambia il residuo o il tasso. Tra due punti si conta dal giorno dopo il primo al secondo compreso.
     *
     * @return list<CarbonImmutable>
     */
    private function breakpoints(LateDue $due, CarbonImmutable $after, CarbonImmutable $end): array
    {
        $points = [$after, $end];

        foreach ($due->payments as $payment) {
            $points[] = $payment['on'];
        }

        foreach ($this->rates->changes() as $day) {
            $points[] = $day->subDay();
        }

        $points = array_filter($points, fn (CarbonImmutable $day) => $day->betweenIncluded($after, $end));
        $unique = [];

        foreach ($points as $day) {
            $unique[$day->toDateString()] = $day;
        }

        ksort($unique);

        return $after->gt($end) ? [] : array_values($unique);
    }
}

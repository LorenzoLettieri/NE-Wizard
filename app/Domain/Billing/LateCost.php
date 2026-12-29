<?php

namespace App\Domain\Billing;

use Carbon\CarbonImmutable;

/**
 * Costo dei ritardi di un anno: valore perso per l'inflazione e interessi di mora che si possono chiedere.
 *
 * Si conta dal giorno dopo la scadenza al giorno del pagamento, o a oggi. Le due cifre non si sommano:
 * la prima è una perdita, la seconda un credito verso il cliente.
 */
final readonly class LateCost
{
    /** Rimborso fisso previsto dal d.lgs. 231/2002, contato nell'anno in cui comincia il ritardo */
    public const FLAT_CENTS = 4000;

    /** @var list<array{due: LateDue, days: int, lost: int, interest: int}>  dalla perdita più alta */
    public array $unpaid;

    /** @var list<array{due: LateDue, days: int, lost: int, interest: int}> */
    public array $paidLate;

    /**
     * @param  list<LateDue>  $dues
     * @param  int  $inflation  punti base all'anno
     * @param  int  $lateInterest  punti base all'anno
     */
    public function __construct(array $dues, int $inflation, int $lateInterest, int $year, CarbonImmutable $today)
    {
        $before = CarbonImmutable::parse(($year - 1).'-12-31');
        $end = CarbonImmutable::parse("{$year}-12-31");
        $rows = [];

        foreach ($dues as $due) {
            $days = (int) $due->dueOn->max($before)->diffInDays($due->until($today)->min($end));

            if ($days > 0) {
                $rows[] = [
                    'due' => $due,
                    'days' => $days,
                    'lost' => self::share($due->cents, $inflation, $days),
                    'interest' => self::share($due->cents, $lateInterest, $days) + ($due->dueOn->addDay()->year === $year ? self::FLAT_CENTS : 0),
                ];
            }
        }

        usort($rows, fn (array $a, array $b) => $b['lost'] <=> $a['lost']);
        $this->unpaid = array_values(array_filter($rows, fn (array $row) => $row['due']->paidOn === null));
        $this->paidLate = array_values(array_filter($rows, fn (array $row) => $row['due']->paidOn !== null));
    }

    /** Quota di un tasso annuo per alcuni giorni */
    public static function share(int $cents, int $points, int $days): int
    {
        return (int) round($cents * $points * $days / (10000 * 365));
    }

    /**
     * Anni toccati da almeno un ritardo, più quello in corso, dal più recente.
     *
     * @param  list<LateDue>  $dues
     * @return list<int>
     */
    public static function years(array $dues, CarbonImmutable $today): array
    {
        $years = [$today->year];

        foreach ($dues as $due) {
            array_push($years, ...range($due->dueOn->addDay()->year, $due->until($today)->year));
        }

        rsort($years);

        return array_values(array_unique($years));
    }
}

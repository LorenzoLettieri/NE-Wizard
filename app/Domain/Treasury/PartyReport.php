<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Quanto ha pagato ogni cliente, o quanto abbiamo pagato a ogni fornitore, in un periodo.
 */
final readonly class PartyReport
{
    /** @var list<array{name: string, total: int, count: int, pending: int, pendingCount: int, lastOn: ?CarbonImmutable, share: float, months: array<string, int>, days: ?int, daysCount: int, isEstimated: bool}>  dal totale più alto */
    public array $parties;

    /** @var array<string, int>  mese Y-m => centesimi, senza buchi */
    public array $months;

    public int $total;

    public int $count;

    public int $pending;

    public int $unverifiedCount;

    /** Giorni medi su tutte le fatture di cui si conosce o si stima la data */
    public ?int $averageDays;

    public int $daysCount;

    public int $estimatedCount;

    /** @param  list<PartyMovement>  $movements */
    public function __construct(private array $movements)
    {
        $settled = array_values(array_filter($movements, fn (PartyMovement $movement) => ! $movement->isPending));
        $this->months = self::monthsBetween($settled);
        $this->total = array_sum(array_map(fn (PartyMovement $movement) => $movement->cents, $settled));
        $this->count = count($settled);
        $this->pending = array_sum(array_map(fn (PartyMovement $movement) => $movement->isPending ? $movement->cents : 0, $movements));
        $this->unverifiedCount = count(array_filter($settled, fn (PartyMovement $movement) => $movement->isUnverified));

        $groups = [];

        foreach ($movements as $movement) {
            $groups[$movement->name][] = $movement;
        }

        $months = $this->months;
        $parties = $allDays = [];
        $estimated = 0;

        foreach ($groups as $name => $group) {
            $party = ['name' => (string) $name, 'total' => 0, 'count' => 0, 'pending' => 0, 'pendingCount' => 0, 'lastOn' => null, 'months' => array_fill_keys(array_keys($months), 0)];
            $days = $guesses = [];

            foreach ($group as $movement) {
                if ($movement->isPending) {
                    $party['pending'] += $movement->cents;
                    $party['pendingCount']++;

                    continue;
                }

                $party['total'] += $movement->cents;
                $party['count']++;
                $party['lastOn'] = $party['lastOn']?->max($movement->on) ?? $movement->on;
                $party['months'][$movement->on->format('Y-m')] += $movement->cents;
                array_push($days, ...$movement->days);
                array_push($guesses, ...$movement->estimatedDays);
            }

            // Una stima vale solo per chi non ha nemmeno una data certa: mescolarle toglierebbe valore a quelle vere
            $isEstimated = $days === [] && $guesses !== [];
            $days = $isEstimated ? $guesses : $days;
            $estimated += $isEstimated ? count($days) : 0;
            array_push($allDays, ...$days);

            $parties[] = $party + [
                'share' => $this->total > 0 ? $party['total'] / $this->total * 100 : 0.0,
                'days' => self::average($days),
                'daysCount' => count($days),
                'isEstimated' => $isEstimated,
            ];
        }

        usort($parties, fn (array $a, array $b) => [$b['total'] + $b['pending'], $a['name']] <=> [$a['total'] + $a['pending'], $b['name']]);

        $this->parties = $parties;
        $this->averageDays = self::average($allDays);
        $this->daysCount = count($allDays);
        $this->estimatedCount = $estimated;
    }

    /** Peso dei primi tre nomi sul totale, in percentuale */
    public function topThreeShare(): float
    {
        return array_sum(array_column(array_slice($this->parties, 0, 3), 'share'));
    }

    /** @return list<PartyMovement>  dal più recente */
    public function movementsOf(string $name): array
    {
        $movements = array_values(array_filter($this->movements, fn (PartyMovement $movement) => $movement->name === $name));
        usort($movements, fn (PartyMovement $a, PartyMovement $b) => $b->on <=> $a->on);

        return $movements;
    }

    /** @param  list<int>  $days */
    private static function average(array $days): ?int
    {
        return $days === [] ? null : (int) round(array_sum($days) / count($days));
    }

    /**
     * @param  list<PartyMovement>  $movements
     * @return array<string, int>
     */
    private static function monthsBetween(array $movements): array
    {
        if ($movements === []) {
            return [];
        }

        $dates = array_map(fn (PartyMovement $movement) => $movement->on, $movements);
        $months = [];

        for ($month = min($dates)->startOfMonth(); $month->lte(max($dates)); $month = $month->addMonth()) {
            $months[$month->format('Y-m')] = 0;
        }

        foreach ($movements as $movement) {
            $months[$movement->on->format('Y-m')] += $movement->cents;
        }

        return $months;
    }
}

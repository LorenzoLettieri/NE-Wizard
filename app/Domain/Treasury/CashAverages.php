<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Incassi e costi mensili sugli ultimi dodici mesi completi.
 */
final readonly class CashAverages
{
    private const MAX_MONTHS = 12;

    private const RELIABLE_MONTHS = 6;

    private const DAYS_IN_MONTH = 30.4;

    /** @var array<string, array{income: int, costs: int}>  per mese Y-m */
    public array $months;

    /** @var list<array{name: string, isFixed: bool, months: array<string, int>, total: int, average: int}>  dal costo più alto */
    public array $categories;

    /** Mesi ai bordi del periodo, lasciati fuori perché caricati solo in parte */
    public int $incompleteMonths;

    public int $averageIncome;

    public int $averageCosts;

    public int $averageFixedCosts;

    /**
     * @param  list<CashMovement>  $movements  senza giri tra conti propri e senza investimenti
     * @param  ?array{CarbonImmutable, CarbonImmutable}  $coverage  primo e ultimo movimento caricato, di qualunque tipo
     * @param  list<string>  $fixedCategories
     */
    public function __construct(array $movements, ?array $coverage, array $fixedCategories = [])
    {
        [$names, $this->incompleteMonths] = $coverage === null ? [[], 0] : $this->completeMonths(...$coverage);
        $months = array_fill_keys($names, ['income' => 0, 'costs' => 0]);
        $categories = [];

        foreach ($movements as $movement) {
            $month = $movement->on->format('Y-m');

            if (! isset($months[$month])) {
                continue;
            }

            if ($movement->cents > 0) {
                $months[$month]['income'] += $movement->cents;

                continue;
            }

            $months[$month]['costs'] -= $movement->cents;
            $name = $movement->category ?? CostBreakdown::NO_CATEGORY;
            $categories[$name] ??= ['name' => $name, 'isFixed' => in_array($name, $fixedCategories, true), 'months' => array_fill_keys($names, 0), 'total' => 0];
            $categories[$name]['months'][$month] -= $movement->cents;
            $categories[$name]['total'] -= $movement->cents;
        }

        $categories = array_map(fn (array $category) => $category + ['average' => $this->perMonth($category['total'], count($names))], array_values($categories));
        usort($categories, fn (array $a, array $b) => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);

        $this->months = $months;
        $this->categories = $categories;
        $this->averageIncome = $this->perMonth(array_sum(array_column($months, 'income')), count($names));
        $this->averageCosts = $this->perMonth(array_sum(array_column($months, 'costs')), count($names));
        $this->averageFixedCosts = $this->perMonth(array_sum(array_column(array_filter($categories, fn (array $category) => $category['isFixed']), 'total')), count($names));
    }

    public function isEmpty(): bool
    {
        return $this->months === [];
    }

    /** Con pochi mesi basta una spesa grande per spostare la media */
    public function isReliable(): bool
    {
        return count($this->months) >= self::RELIABLE_MONTHS;
    }

    /** Per quanti giorni basta il saldo senza nuovi incassi. Null se il saldo o i costi non si conoscono */
    public static function autonomyDays(?int $balanceCents, int $monthlyCostCents): ?int
    {
        return match (true) {
            $balanceCents === null => null,
            $balanceCents <= 0 => 0,
            $monthlyCostCents <= 0 => null,
            default => (int) round($balanceCents / $monthlyCostCents * self::DAYS_IN_MONTH),
        };
    }

    /** @return array{list<string>, int}  mesi da usare e quanti ai bordi sono incompleti */
    private function completeMonths(CarbonImmutable $first, CarbonImmutable $last): array
    {
        $months = [];

        for ($month = $first->startOfMonth(); $month->lte($last); $month = $month->addMonth()) {
            $months[] = $month->format('Y-m');
        }

        $loaded = count($months);

        if (count($months) > 1 && $last->day < 25) {
            array_pop($months);
        }

        if (count($months) > 1 && $first->day > 7) {
            array_shift($months);
        }

        return [array_slice($months, -self::MAX_MONTHS), $loaded - count($months)];
    }

    private function perMonth(int $cents, int $months): int
    {
        return $months === 0 ? 0 : (int) round($cents / $months);
    }
}

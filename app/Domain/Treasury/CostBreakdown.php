<?php

namespace App\Domain\Treasury;

/**
 * Entrate e uscite di un periodo, mese per mese e per categoria di spesa.
 */
final readonly class CostBreakdown
{
    public const NO_CATEGORY = 'Senza categoria';

    /** @var array<string, array{income: int, costs: int}>  per mese Y-m, senza buchi */
    public array $months;

    /** @var list<array{name: string, total: int, count: int, share: float, months: array<string, int>}>  dalla spesa più alta */
    public array $categories;

    public int $income;

    public int $costs;

    /** @param  list<CashMovement>  $movements  senza giri tra conti propri */
    public function __construct(array $movements)
    {
        $months = [];

        if ($movements !== []) {
            $dates = array_map(fn (CashMovement $movement) => $movement->on, $movements);

            for ($month = min($dates)->startOfMonth(); $month->lte(max($dates)); $month = $month->addMonth()) {
                $months[$month->format('Y-m')] = ['income' => 0, 'costs' => 0];
            }
        }

        $empty = array_fill_keys(array_keys($months), 0);
        $categories = [];

        foreach ($movements as $movement) {
            $month = $movement->on->format('Y-m');

            if ($movement->cents > 0) {
                $months[$month]['income'] += $movement->cents;

                continue;
            }

            $name = $movement->category ?? self::NO_CATEGORY;
            $categories[$name] ??= ['name' => $name, 'total' => 0, 'count' => 0, 'months' => $empty];
            $categories[$name]['total'] -= $movement->cents;
            $categories[$name]['count']++;
            $categories[$name]['months'][$month] -= $movement->cents;
            $months[$month]['costs'] -= $movement->cents;
        }

        $this->months = $months;
        $this->income = array_sum(array_column($months, 'income'));
        $this->costs = $costs = array_sum(array_column($months, 'costs'));

        $categories = array_map(fn (array $category) => $category + ['share' => $costs > 0 ? $category['total'] / $costs * 100 : 0.0], array_values($categories));
        usort($categories, fn (array $a, array $b) => [$b['total'], $a['name']] <=> [$a['total'], $b['name']]);
        $this->categories = $categories;
    }

    public function isEmpty(): bool
    {
        return $this->months === [];
    }
}

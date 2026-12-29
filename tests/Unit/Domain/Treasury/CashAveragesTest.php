<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\CashAverages;
use App\Domain\Treasury\CashMovement;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class CashAveragesTest extends TestCase
{
    public function test_incomplete_edge_months_are_left_out(): void
    {
        $months = fn (string $from, string $to) => array_keys($this->averages([], $from, $to)->months);

        $this->assertSame(['2026-02', '2026-03'], $months('2026-01-08', '2026-04-24'));
        $this->assertSame(['2026-01', '2026-02', '2026-03', '2026-04'], $months('2026-01-07', '2026-04-25'));
        // Un solo mese si usa comunque, anche se incompleto
        $this->assertSame(['2026-01'], $months('2026-01-10', '2026-01-12'));
        $this->assertSame(2, $this->averages([], '2026-01-08', '2026-04-24')->incompleteMonths);
    }

    public function test_only_the_last_twelve_months_count(): void
    {
        $averages = $this->averages([['2025-01-10', 999900], ['2026-06-10', 120000]], '2025-01-01', '2026-06-30');

        $this->assertCount(12, $averages->months);
        $this->assertSame(['2025-07', 10000], [array_key_first($averages->months), $averages->averageIncome]);
    }

    public function test_costs_are_grouped_by_category_and_averaged_over_every_month(): void
    {
        $averages = $this->averages([
            ['2026-01-10', -30000, 'Auto'],
            ['2026-02-10', -10000, 'Auto'],
            ['2026-02-11', -100000, null],
            ['2026-02-12', 50000],
        ], '2026-01-01', '2026-02-28', ['Auto']);

        $this->assertSame([['Altro', 100000, 50000, false], ['Auto', 40000, 20000, true]], array_map(fn ($category) => [$category['name'], $category['total'], $category['average'], $category['isFixed']], $averages->categories));
        $this->assertSame(['2026-01' => 30000, '2026-02' => 10000], $averages->categories[1]['months']);
        $this->assertSame([25000, 70000, 20000], [$averages->averageIncome, $averages->averageCosts, $averages->averageFixedCosts]);
        $this->assertFalse($averages->isReliable());
    }

    public function test_autonomy_is_unknown_without_balance_or_costs(): void
    {
        $this->assertSame(61, CashAverages::autonomyDays(200000, 100000));
        $this->assertSame(0, CashAverages::autonomyDays(-5000, 100000));
        $this->assertNull(CashAverages::autonomyDays(null, 100000));
        $this->assertNull(CashAverages::autonomyDays(200000, 0));
        $this->assertTrue((new CashAverages([], null))->isEmpty());
    }

    /** @param  list<array{0: string, 1: int, 2?: ?string, 3?: bool}>  $movements */
    private function averages(array $movements, string $from, string $to, array $fixed = []): CashAverages
    {
        return new CashAverages(
            array_map(fn (array $row) => new CashMovement(CarbonImmutable::parse($row[0]), $row[1], $row[2] ?? null), $movements),
            [CarbonImmutable::parse($from), CarbonImmutable::parse($to)],
            $fixed,
        );
    }
}

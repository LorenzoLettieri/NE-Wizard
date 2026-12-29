<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\CashMovement;
use App\Domain\Treasury\CostBreakdown;
use App\Domain\Treasury\PartyMovement;
use App\Domain\Treasury\PartyReport;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class PartyReportTest extends TestCase
{
    private function movement(string $name, string $on, int $cents, mixed ...$more): PartyMovement
    {
        return new PartyMovement($name, CarbonImmutable::parse($on), $cents, ...$more);
    }

    public function test_it_groups_by_name_and_keeps_pending_transfers_out_of_the_sum(): void
    {
        $report = new PartyReport([
            $this->movement('Rossi', '2026-10-05', 10000, days: [30, 60]),
            $this->movement('Rossi', '2026-12-05', 20000),
            $this->movement('Verdi', '2026-12-06', 10000, estimatedDays: [15]),
            $this->movement('Verdi', '2026-12-20', 50000, isPending: true),
            $this->movement('Bianchi', '2026-12-21', 5000, isPending: true),
        ]);

        $this->assertSame([40000, 3, 55000], [$report->total, $report->count, $report->pending]);
        $this->assertSame(['Verdi', 'Rossi', 'Bianchi'], array_column($report->parties, 'name'));
        $this->assertSame(['2026-10' => 10000, '2026-11' => 0, '2026-12' => 30000], $report->months);

        [$verdi, $rossi, $bianchi] = $report->parties;
        $this->assertSame([30000, 2, 75.0, 45, false], [$rossi['total'], $rossi['count'], $rossi['share'], $rossi['days'], $rossi['isEstimated']]);
        $this->assertSame('2026-12-05', $rossi['lastOn']->toDateString());
        $this->assertSame([10000, 50000, 15, true], [$verdi['total'], $verdi['pending'], $verdi['days'], $verdi['isEstimated']]);
        $this->assertSame([0, null, null], [$bianchi['total'], $bianchi['lastOn'], $bianchi['days']]);
        $this->assertSame([35, 3, 1], [$report->averageDays, $report->daysCount, $report->estimatedCount]);
        $this->assertSame(['2026-12-20', '2026-12-06'], array_map(fn (PartyMovement $movement) => $movement->on->toDateString(), $report->movementsOf('Verdi')));
    }

    public function test_an_estimate_is_ignored_when_a_real_date_exists(): void
    {
        $report = new PartyReport([$this->movement('Rossi', '2026-10-05', 1, days: [10]), $this->movement('Rossi', '2026-10-06', 1, estimatedDays: [90])]);

        $this->assertSame([10, 0], [$report->averageDays, $report->estimatedCount]);
    }

    public function test_an_empty_period_has_no_months(): void
    {
        $report = new PartyReport([]);

        $this->assertSame([[], [], 0, null], [$report->parties, $report->months, $report->total, $report->averageDays]);
        $this->assertTrue((new CostBreakdown([]))->isEmpty());
    }

    public function test_costs_are_split_by_month_and_category(): void
    {
        $movement = fn (string $on, int $cents, ?string $category = null) => new CashMovement(CarbonImmutable::parse($on), $cents, $category);
        $breakdown = new CostBreakdown([$movement('2026-10-31', -3000, 'Auto'), $movement('2026-12-01', -1000, 'Auto'), $movement('2026-12-02', -4000), $movement('2026-12-03', 9000)]);

        $this->assertSame([9000, 8000], [$breakdown->income, $breakdown->costs]);
        $this->assertSame(['income' => 0, 'costs' => 0], $breakdown->months['2026-11']);
        $this->assertSame(['name' => 'Auto', 'total' => 4000, 'count' => 2, 'months' => ['2026-10' => 3000, '2026-11' => 0, '2026-12' => 1000], 'share' => 50.0], $breakdown->categories[0]);
        $this->assertSame(CostBreakdown::NO_CATEGORY, $breakdown->categories[1]['name']);
    }
}

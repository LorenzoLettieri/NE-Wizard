<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\CashForecast;
use App\Domain\Treasury\ForecastEntry;
use App\Domain\Treasury\ForecastMonth;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** Oggi è il 15/03/2026 */
class CashForecastTest extends TestCase
{
    public function test_each_month_starts_where_the_previous_ends(): void
    {
        $forecast = $this->forecast(10000, dues: [$this->entry(3000, '2026-04-10')], expenses: [
            $this->entry(-2000, '2026-03-27'), $this->entry(-2000, '2026-04-27'), $this->entry(-2000, '2026-05-27'), $this->entry(-2000, '2026-06-27'),
        ]);

        $this->assertSame(['2026-03' => 10000, '2026-04' => 8000, '2026-05' => 9000, '2026-06' => 7000], array_map(fn (ForecastMonth $month) => $month->openingCents, $forecast->months));
        $this->assertSame([5000, 0, 2000], [$forecast->months['2026-06']->closingCents, $forecast->months['2026-06']->incomeCents, $forecast->months['2026-06']->expenseCents]);
    }

    public function test_overdue_and_undated_invoices_stay_out_of_the_balance(): void
    {
        $forecast = $this->forecast(0, dues: [$this->entry(700, '2026-03-14'), $this->entry(300, null), $this->entry(50, '2026-03-15')]);

        $this->assertSame(50, $forecast->months['2026-03']->closingCents);
        $this->assertSame([700, 300], [CashForecast::total($forecast->overdue), CashForecast::total($forecast->undated)]);
    }

    public function test_expenses_with_a_past_day_count_today(): void
    {
        $month = $this->forecast(0, expenses: [$this->entry(-100, '2026-02-10'), $this->entry(-200, '2026-03-05')])->months['2026-03'];

        $this->assertSame(['2026-03-15', '2026-03-15'], array_map(fn (array $row) => $row['entry']->on->toDateString(), $month->rows));
        $this->assertSame(-300, $month->closingCents);
    }

    public function test_the_lowest_point_counts_expenses_before_income(): void
    {
        $forecast = $this->forecast(1000, dues: [$this->entry(5000, '2026-04-20')], expenses: [$this->entry(-800, '2026-03-20'), $this->entry(-800, '2026-04-20')]);

        $this->assertNull($forecast->months['2026-03']->negativeFrom());
        // Il 20 aprile l'affitto esce prima dell'incasso dello stesso giorno
        [$cents, $on] = $forecast->months['2026-04']->lowest();
        $this->assertSame([-600, '2026-04-20', '2026-04-20'], [$cents, $on->toDateString(), $forecast->months['2026-04']->negativeFrom()->toDateString()]);
    }

    public function test_a_month_already_below_zero_has_no_first_day(): void
    {
        $month = $this->forecast(-1)->months['2026-03'];

        $this->assertSame([-1, null], $month->lowest());
        $this->assertNull($month->negativeFrom());
    }

    public function test_entries_beyond_the_fourth_month_are_ignored(): void
    {
        $this->assertSame(0, $this->forecast(0, dues: [$this->entry(100, '2026-07-01')])->months['2026-06']->closingCents);
    }

    private function forecast(int $balance, array $dues = [], array $expenses = []): CashForecast
    {
        return new CashForecast($balance, $dues, $expenses, CarbonImmutable::parse('2026-03-15'));
    }

    private function entry(int $cents, ?string $day): ForecastEntry
    {
        return new ForecastEntry('Voce', $cents, $day === null ? null : CarbonImmutable::parse($day));
    }
}

<?php

namespace Tests\Unit\Domain\Billing;

use App\Domain\Billing\LateCost;
use App\Domain\Billing\LateDue;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class LateCostTest extends TestCase
{
    public function test_a_late_payment_loses_value_and_earns_interest(): void
    {
        // 10.000 € scaduti il 31/05 e pagati il 31/07
        $row = $this->cost([$this->due('2026-05-31', '2026-07-31')])->paidLate[0];

        $this->assertSame([61, (int) round(1000000 * 0.05 * 61 / 365), (int) round(1000000 * 0.10 * 61 / 365) + LateCost::FLAT_CENTS], [$row['days'], $row['lost'], $row['interest']]);
    }

    public function test_an_unpaid_invoice_counts_until_today(): void
    {
        $cost = $this->cost([$this->due('2026-12-08')]);

        $this->assertSame([10, []], [$cost->unpaid[0]['days'], $cost->paidLate]);
    }

    public function test_each_year_counts_only_its_days(): void
    {
        $due = $this->due('2025-12-21', '2026-01-10');
        $interest = (int) round(1000000 * 0.10 * 10 / 365);

        // I 40 € fissi valgono una volta sola, nell'anno in cui comincia il ritardo
        $this->assertSame([10, $interest + LateCost::FLAT_CENTS], $this->daysAndInterest($this->cost([$due], 2025)));
        $this->assertSame([10, $interest], $this->daysAndInterest($this->cost([$due], 2026)));
        $this->assertSame([], $this->cost([$due], 2027)->paidLate);
    }

    public function test_a_delay_starting_on_the_first_of_january_belongs_to_the_new_year(): void
    {
        $cost = $this->cost([$this->due('2025-12-31', '2026-01-02')]);

        $this->assertSame([2, (int) round(1000000 * 0.10 * 2 / 365) + LateCost::FLAT_CENTS], $this->daysAndInterest($cost));
    }

    public function test_the_highest_loss_comes_first(): void
    {
        $cost = $this->cost([$this->due('2026-12-01'), $this->due('2026-01-01')]);

        $this->assertSame(['2026-01-01', '2026-12-01'], array_map(fn (array $row) => $row['due']->dueOn->toDateString(), $cost->unpaid));
    }

    public function test_the_years_go_from_the_first_delay_to_today(): void
    {
        $today = CarbonImmutable::parse('2026-12-18');

        $this->assertSame([2026], LateCost::years([], $today));
        $this->assertSame([2026, 2025, 2024], LateCost::years([$this->due('2024-05-01')], $today));
        $this->assertSame([2026, 2024], LateCost::years([$this->due('2024-05-01', '2024-06-01')], $today));
    }

    private function due(string $dueOn, ?string $paidOn = null): LateDue
    {
        return new LateDue('1/A', 'Cliente', 1000000, CarbonImmutable::parse($dueOn), $paidOn === null ? null : CarbonImmutable::parse($paidOn));
    }

    /** @param  list<LateDue>  $dues */
    private function cost(array $dues, int $year = 2026): LateCost
    {
        return new LateCost($dues, 500, 1000, $year, CarbonImmutable::parse('2026-12-18'));
    }

    private function daysAndInterest(LateCost $cost): array
    {
        return [$cost->paidLate[0]['days'], $cost->paidLate[0]['interest']];
    }
}

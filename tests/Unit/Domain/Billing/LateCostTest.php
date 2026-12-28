<?php

namespace Tests\Unit\Domain\Billing;

use App\Domain\Billing\LateCost;
use App\Domain\Billing\LateDue;
use App\Domain\Billing\LateInterestRates;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class LateCostTest extends TestCase
{
    /** Caso che il pacchetto sbaglia: usava un solo tasso per tutto il periodo */
    public function test_late_interest_across_two_semesters_uses_both_rates(): void
    {
        // 10.000 € scaduti il 31/05, pagati il 31/07: 30 giorni al 10%, 31 al 12%
        $cost = $this->cost([$this->due('2026-05-31', [['2026-07-31', 1000000]])], ['2026-01-01' => 1000, '2026-07-01' => 1200]);

        $this->assertSame(61, $cost->rows[0]['days']);
        $this->assertSame((int) round(1000000 * (30 * 0.10 + 31 * 0.12) / 365), $cost->rows[0]['interestCents']);
        $this->assertTrue($cost->rows[0]['isPaid']);
    }

    public function test_interest_follows_the_residual_day_by_day(): void
    {
        // 10 giorni su 10.000 €, poi 10 giorni su 4.000 €
        $cost = $this->cost([$this->due('2026-03-01', [['2026-03-11', 600000], ['2026-03-21', 400000]])], ['2026-01-01' => 1000], 500);

        $this->assertSame((int) round((1000000 * 10 + 400000 * 10) * 0.10 / 365), $cost->rows[0]['interestCents']);
        $this->assertSame((int) round((1000000 * 10 + 400000 * 10) * 0.05 / 365), $cost->rows[0]['inflationCents']);
    }

    public function test_payments_on_time_cost_nothing(): void
    {
        $cost = $this->cost([$this->due('2026-03-01', [['2026-03-01', 1000000]]), $this->due('2026-12-31')], ['2026-01-01' => 1000]);

        $this->assertSame([], $cost->rows);
        $this->assertSame(['inflation' => null, 'interest' => 0, 'flat' => 0, 'withoutRate' => 0], $cost->totals());
    }

    public function test_each_year_counts_only_its_days(): void
    {
        $due = $this->due('2025-12-21', [['2026-01-10', 1000000]]);
        $rates = ['2025-01-01' => 1000];

        $this->assertSame([10, LateCost::FLAT_CENTS], $this->daysAndFlat($this->cost([$due], $rates, year: 2025)));
        $this->assertSame([10, 0], $this->daysAndFlat($this->cost([$due], $rates, year: 2026)));
        $this->assertSame([], $this->cost([$due], $rates, year: 2027)->rows);
    }

    public function test_a_delay_starting_on_the_first_of_january_belongs_to_the_new_year(): void
    {
        $cost = $this->cost([$this->due('2025-12-31', [['2026-01-02', 1000000]])], ['2025-01-01' => 1000]);

        $this->assertSame([2, LateCost::FLAT_CENTS], $this->daysAndFlat($cost));
    }

    public function test_the_flat_amount_is_due_once_per_invoice(): void
    {
        $cost = $this->cost([$this->due('2026-03-31'), $this->due('2026-02-28'), $this->due('2026-02-28', invoiceId: 2)], ['2026-01-01' => 1000]);

        $this->assertSame(2 * LateCost::FLAT_CENTS, $cost->totals()['flat']);
    }

    public function test_without_a_valid_rate_the_interest_is_unknown(): void
    {
        $cost = $this->cost([$this->due('2026-05-31', [['2026-07-31', 1000000]])], ['2026-07-01' => 1200], 500);

        $this->assertNull($cost->rows[0]['interestCents']);
        $this->assertSame(1, $cost->totals()['withoutRate']);
        $this->assertGreaterThan(0, $cost->totals()['inflation']);
        $this->assertNull($this->cost([$this->due('2026-05-31')], [])->rows[0]['interestCents']);
    }

    public function test_dues_paid_on_an_unknown_date_are_left_out_and_counted(): void
    {
        $cost = $this->cost([$this->due('2026-05-31', [[null, 1000000]])], ['2026-01-01' => 1000]);

        $this->assertSame([[], 1], [$cost->rows, $cost->undatedCount]);
    }

    public function test_an_open_due_counts_until_today(): void
    {
        $cost = $this->cost([$this->due('2026-12-08')], ['2026-01-01' => 1000]);

        $this->assertSame([10, false], [$cost->rows[0]['days'], $cost->rows[0]['isPaid']]);
    }

    public function test_the_last_rate_expires_after_six_months(): void
    {
        $rates = new LateInterestRates(['2026-07-01' => 1040, '2026-01-01' => 1015]);

        $this->assertFalse($rates->isOutdated(CarbonImmutable::parse('2026-12-31')));
        $this->assertTrue($rates->isOutdated(CarbonImmutable::parse('2027-01-01')));
        $this->assertSame([null, 1015, 1040], [$rates->on(CarbonImmutable::parse('2025-12-31')), $rates->on(CarbonImmutable::parse('2026-06-30')), $rates->on(CarbonImmutable::parse('2026-07-01'))]);
        $this->assertFalse((new LateInterestRates([]))->isOutdated(CarbonImmutable::parse('2027-01-01')));
    }

    /** @param  list<array{?string, int}>  $payments */
    private function due(string $dueOn, array $payments = [], int $invoiceId = 1): LateDue
    {
        return new LateDue($invoiceId, "{$invoiceId}/A", 'Cliente', 1000000, CarbonImmutable::parse($dueOn), array_map(
            fn (array $payment) => ['on' => $payment[0] === null ? null : CarbonImmutable::parse($payment[0]), 'cents' => $payment[1]],
            $payments,
        ));
    }

    private function cost(array $dues, array $rates, ?int $inflation = null, int $year = 2026): LateCost
    {
        return new LateCost($dues, new LateInterestRates($rates), $inflation, $year, CarbonImmutable::parse('2026-12-18'));
    }

    private function daysAndFlat(LateCost $cost): array
    {
        return [$cost->rows[0]['days'], $cost->rows[0]['flatCents']];
    }
}

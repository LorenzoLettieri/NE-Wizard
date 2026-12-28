<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\CashForecast;
use App\Domain\Treasury\ForecastEntry;
use App\Domain\Treasury\RecurringItem;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class CashForecastTest extends TestCase
{
    /** Caso che il pacchetto sbaglia: tutta la fattura finiva nella prima scadenza */
    public function test_an_invoice_in_three_instalments_appears_in_three_months(): void
    {
        $forecast = $this->forecast(0, dues: [
            $this->due(1, 1000, '2026-03-31'), $this->due(2, 1000, '2026-04-30'), $this->due(3, 1000, '2026-05-31'),
        ]);

        $this->assertSame([1000, 1000, 1000, 0], array_map(fn ($month) => $month->incomeCents, $forecast->months));
        $this->assertSame([1000, 2000, 3000, 3000], array_map(fn ($month) => $month->closingCents, $forecast->months));
    }

    /** Caso che il pacchetto sbaglia: "non attiva a marzo" valeva anche per i mesi dopo */
    public function test_skipping_march_does_not_remove_april(): void
    {
        $forecast = $this->forecast(0, recurring: [$this->item(500, 27, settled: ['2026-03'])]);

        $this->assertSame([0, 500, 500, 500], array_map(fn ($month) => $month->expenseCents, $forecast->months));
    }

    public function test_months_are_chained_to_the_account_balance(): void
    {
        $forecast = $this->forecast(10000, dues: [$this->due(1, 3000, '2026-04-10')], recurring: [$this->item(2000, 27)]);

        $this->assertSame([10000, 8000, 9000, 7000], array_map(fn ($month) => $month->openingCents, $forecast->months));
        $this->assertSame(5000, $forecast->months[3]->closingCents);
        $this->assertNull($forecast->firstNegativeOn);
    }

    public function test_overdue_and_undated_dues_stay_out_of_the_balance(): void
    {
        $forecast = $this->forecast(0, dues: [$this->due(1, 700, '2026-03-14'), $this->due(2, 300, null), $this->due(3, 50, '2026-03-15')]);

        $this->assertSame(50, $forecast->months[0]->closingCents);
        $this->assertSame([700, 300], [CashForecast::total($forecast->overdue), CashForecast::total($forecast->undated)]);
    }

    public function test_expenses_with_a_past_day_count_today(): void
    {
        $forecast = $this->forecast(0, expenses: [
            new ForecastEntry(ForecastEntry::PLANNED, 1, 'Vecchia', -100, CarbonImmutable::parse('2026-02-10')),
        ], recurring: [$this->item(200, 5)]);

        $this->assertSame(['2026-03-15', '2026-03-15'], array_map(fn ($row) => $row['entry']->on->toDateString(), $forecast->months[0]->rows));
        $this->assertSame(-300, $forecast->months[0]->closingCents);
    }

    public function test_reports_the_first_negative_day(): void
    {
        $forecast = $this->forecast(1000, dues: [$this->due(1, 5000, '2026-04-20')], recurring: [$this->item(800, 20)]);

        // Il 20 aprile l'affitto esce prima dell'incasso dello stesso giorno
        $this->assertSame('2026-04-20', $forecast->firstNegativeOn->toDateString());
        $this->assertSame('2026-03-15', $this->forecast(-1)->firstNegativeOn->toDateString());
    }

    public function test_without_a_known_balance_there_are_flows_but_no_totals(): void
    {
        $forecast = $this->forecast(null, recurring: [$this->item(800, 20)]);

        $this->assertSame([null, null, 800], [$forecast->months[0]->openingCents, $forecast->months[0]->closingCents, $forecast->months[0]->expenseCents]);
        $this->assertNull($forecast->firstNegativeOn);
    }

    public function test_recurring_items_respect_their_period_and_short_months(): void
    {
        $item = new RecurringItem(1, 'Affitto', 100, 31, CarbonImmutable::parse('2026-04-01'), CarbonImmutable::parse('2026-05-01'));
        $forecast = $this->forecast(0, recurring: [$item]);

        $this->assertSame([0, 100, 100, 0], array_map(fn ($month) => $month->expenseCents, $forecast->months));
        $this->assertSame('2026-04-30', $forecast->months[1]->rows[0]['entry']->on->toDateString());
    }

    public function test_entries_beyond_the_fourth_month_are_ignored(): void
    {
        $this->assertSame(0, $this->forecast(0, dues: [$this->due(1, 100, '2026-07-01')])->months[3]->closingCents);
    }

    private function forecast(?int $balance, array $dues = [], array $expenses = [], array $recurring = []): CashForecast
    {
        return new CashForecast($balance, $dues, $expenses, $recurring, CarbonImmutable::parse('2026-03-15'));
    }

    private function due(int $id, int $cents, ?string $day): ForecastEntry
    {
        return new ForecastEntry(ForecastEntry::DUE, $id, 'Fattura', $cents, $day === null ? null : CarbonImmutable::parse($day));
    }

    private function item(int $cents, int $day, array $settled = []): RecurringItem
    {
        return new RecurringItem(1, 'Affitto', $cents, $day, CarbonImmutable::parse('2026-01-01'), settledMonths: $settled);
    }
}

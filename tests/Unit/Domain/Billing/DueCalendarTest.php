<?php

namespace Tests\Unit\Domain\Billing;

use App\Domain\Billing\DueCalendar;
use App\Domain\Billing\DueLine;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class DueCalendarTest extends TestCase
{
    private function calendar(): DueCalendar
    {
        $date = fn (string $date) => CarbonImmutable::parse($date);

        return new DueCalendar([
            new DueLine(1000, $date('2025-12-31')),
            new DueLine(2000, $date('2026-12-27'), 500),
            new DueLine(3000, $date('2026-12-28')),
            new DueLine(4000, $date('2027-01-27')),
            new DueLine(5000, $date('2027-01-28')),
            new DueLine(6000, null),
        ], $date('2026-12-28'));
    }

    public function test_summary_buckets(): void
    {
        $this->assertSame(
            ['overdue' => 2500, 'soon' => 7000, 'later' => 5000, 'undated' => 6000, 'total' => 20500],
            $this->calendar()->summary(),
        );
    }

    public function test_previous_years_stay_out_of_the_total(): void
    {
        $year = $this->calendar()->year(2026);

        $this->assertSame(4500, $year['months'][12]['cents']);
        $this->assertSame(4500, $year['total']);
        $this->assertSame(1000, $year['before']);
        $this->assertSame(12, $year['top']);
        $this->assertSame($year['count'], $year['months'][12]['count']);
        $this->assertNull((new DueCalendar([], CarbonImmutable::parse('2026-12-28')))->year(2026)['top']);
        $this->assertSame([2025, 2026, 2027], $this->calendar()->years());
    }
}

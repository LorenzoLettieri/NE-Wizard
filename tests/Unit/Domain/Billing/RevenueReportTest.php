<?php

namespace Tests\Unit\Domain\Billing;

use App\Domain\Billing\RevenueDocument;
use App\Domain\Billing\RevenueReport;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class RevenueReportTest extends TestCase
{
    private function document(string $number, string $date = '2026-01-10', int $taxable = 1000): RevenueDocument
    {
        return new RevenueDocument($number, CarbonImmutable::parse($date), $taxable, (int) ($taxable * 0.1), (int) ($taxable * 1.1), $taxable < 0);
    }

    public function test_credit_notes_are_subtracted(): void
    {
        $report = new RevenueReport([$this->document('1'), $this->document('NC', '2026-01-20', -400), $this->document('2', '2026-03-05', 2000)]);

        $this->assertSame([2600, 260, 2860], [$report->taxable, $report->vat, $report->total]);
        $this->assertSame(['2026-01' => 660, '2026-03' => 2200], $report->months);
        $this->assertSame([2, 1], [$report->invoiceCount(), $report->creditNotes]);
        $this->assertTrue((new RevenueReport([]))->isEmpty());
    }

    public function test_missing_numbers_are_listed_by_series_from_the_first(): void
    {
        $numbers = fn (string ...$numbers): array => (new RevenueReport(array_map($this->document(...), $numbers)))->missingNumbers();

        $this->assertSame([['1/A', '2/A', '4/A']], $numbers('3/A', '5/A'));
        $this->assertSame([['2/B']], $numbers('1/A', '2/a', '1/B', '3/B'));
        $this->assertSame([], $numbers('1', '2', '3'));
        // Un codice o un anno non sono un progressivo
        $this->assertSame([], $numbers('20260015', 'senza numero'));
    }
}

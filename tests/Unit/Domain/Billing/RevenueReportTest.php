<?php

namespace Tests\Unit\Domain\Billing;

use App\Domain\Billing\RevenueDocument;
use App\Domain\Billing\RevenueReport;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class RevenueReportTest extends TestCase
{
    private function document(string $number, string $date, ?int $taxable = 1000, int $client = 1): RevenueDocument
    {
        return new RevenueDocument($number, CarbonImmutable::parse($date), $client, "Cliente {$client}", $taxable, (int) ($taxable / 10), $taxable === null ? 5000 : (int) ($taxable * 1.1));
    }

    private function report(array $documents, array $collections = [], string $today = '2026-05-15'): RevenueReport
    {
        return new RevenueReport(2026, $documents, array_map(fn (array $row) => [CarbonImmutable::parse($row[0]), $row[1]], $collections), CarbonImmutable::parse($today));
    }

    public function test_credit_notes_are_subtracted_and_collections_follow_the_payment_date(): void
    {
        $report = $this->report(
            [$this->document('1', '2026-01-10'), $this->document('2', '2026-01-20', -400), $this->document('9', '2025-12-31')],
            [['2026-03-01', 700], ['2025-12-31', 999]],
        );

        $this->assertSame(['taxable' => 600, 'vat' => 60, 'total' => 660, 'collected' => 700], $report->totals());
        $this->assertSame(600, $report->months()[1]['taxable']);
        $this->assertSame(700, $report->months()[3]['collected']);
    }

    public function test_clients_are_sorted_with_their_share(): void
    {
        $clients = $this->report([$this->document('1', '2026-01-10', 1000, 1), $this->document('2', '2026-01-11', 3000, 2)])->clients();

        $this->assertSame(['Cliente 2', 'Cliente 1'], array_column($clients, 'name'));
        $this->assertSame(75.0, $clients[0]['share']);
    }

    public function test_only_finished_months_are_reported_as_empty(): void
    {
        $this->assertSame([2, 4], $this->report([$this->document('1', '2026-01-10'), $this->document('2', '2026-03-10')])->emptyMonths());
        $this->assertSame([], $this->report([])->emptyMonths());
    }

    public function test_missing_numbers_by_series(): void
    {
        $documents = array_map(fn (string $number) => $this->document($number, '2026-01-10'), ['1/A', '2/A', '5/A', '7/B', '8/B', '10/2026', '12/2026', 'ACCONTO']);

        $this->assertSame(['3/A', '4/A', '11'], $this->report($documents)->missingNumbers());
    }

    public function test_documents_without_taxable_stay_out(): void
    {
        $report = $this->report([$this->document('1', '2026-01-10', null)]);

        $this->assertSame(0, $report->totals()['total']);
        $this->assertSame(1, $report->documentsWithoutTaxable());
    }
}

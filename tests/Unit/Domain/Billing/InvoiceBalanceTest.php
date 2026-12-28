<?php

namespace Tests\Unit\Domain\Billing;

use App\Domain\Billing\DueLine;
use App\Domain\Billing\InvoiceBalance;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class InvoiceBalanceTest extends TestCase
{
    private function balance(DueLine ...$dues): InvoiceBalance
    {
        return new InvoiceBalance($dues, CarbonImmutable::parse('2026-12-28'));
    }

    private function date(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date);
    }

    public function test_partial_payment_leaves_a_residual(): void
    {
        $balance = $this->balance(new DueLine(100000, $this->date('2027-01-15'), 50000));

        $this->assertSame(50000, $balance->residualCents());
        $this->assertSame(InvoiceBalance::PARTIAL, $balance->status());
        $this->assertFalse($balance->isOverdue());
    }

    public function test_status_open_and_settled(): void
    {
        $this->assertSame(InvoiceBalance::OPEN, $this->balance(new DueLine(100))->status());
        $this->assertSame(InvoiceBalance::SETTLED, $this->balance(new DueLine(100, null, 100))->status());
    }

    public function test_due_today_is_not_overdue(): void
    {
        $this->assertFalse($this->balance(new DueLine(100, $this->date('2026-12-28')))->isOverdue());
        $this->assertTrue($this->balance(new DueLine(100, $this->date('2026-12-27')))->isOverdue());
    }

    public function test_overdue_counts_only_late_installments(): void
    {
        $balance = $this->balance(
            new DueLine(1000, $this->date('2026-10-28'), 1000),
            new DueLine(1000, $this->date('2026-11-28'), 400),
            new DueLine(1000, $this->date('2027-01-28')),
        );

        $this->assertSame(600, $balance->overdueCents());
        $this->assertSame(30, $balance->daysLate());
        $this->assertSame('2026-11-28', $balance->nextDueOn()->toDateString());
    }
}

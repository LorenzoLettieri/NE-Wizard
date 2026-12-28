<?php

namespace Tests\Unit\Domain\Billing;

use App\Domain\Billing\DueLine;
use App\Domain\Billing\DueSchedule;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class DueScheduleTest extends TestCase
{
    public function test_term_is_counted_in_days(): void
    {
        $due = DueSchedule::afterDays(CarbonImmutable::parse('2026-01-31'), 30, 1000);

        $this->assertSame('2026-03-02', $due->dueOn->toDateString());
    }

    public function test_leftover_cents_go_to_the_last_installment(): void
    {
        $dues = DueSchedule::installments(CarbonImmutable::parse('2026-01-01'), [30, 60, 90], 10000);

        $this->assertSame([3333, 3333, 3334], array_map(fn (DueLine $due) => $due->amountCents, $dues));
        $this->assertSame('2026-04-01', $dues[2]->dueOn->toDateString());
    }
}

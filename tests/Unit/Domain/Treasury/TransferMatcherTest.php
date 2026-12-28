<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\BankMovement;
use App\Domain\Treasury\PendingTransfer;
use App\Domain\Treasury\TransferMatcher;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class TransferMatcherTest extends TestCase
{
    public function test_matches_same_amount_from_three_days_before_to_seven_after(): void
    {
        $transfers = [$this->transfer(1, '2026-06-10', 5000)];

        foreach (['2026-06-06' => false, '2026-06-07' => true, '2026-06-17' => true, '2026-06-18' => false] as $day => $expected) {
            $this->assertSame($expected ? [1 => 9] : [], TransferMatcher::propose($transfers, [$this->movement(9, $day, 5000)]), $day);
        }
    }

    public function test_prefers_the_movement_naming_the_beneficiary(): void
    {
        $matches = TransferMatcher::propose([$this->transfer(1, '2026-06-10', 5000)], [
            $this->movement(8, '2026-06-10', 5000),
            $this->movement(9, '2026-06-12', 5000, 'VS DISP MARIO ROSSI'),
        ]);

        $this->assertSame([1 => 9], $matches);
    }

    public function test_late_execution_needs_the_beneficiary_name(): void
    {
        $transfers = [$this->transfer(1, '2026-06-10', 5000)];

        $this->assertSame([], TransferMatcher::propose($transfers, [$this->movement(9, '2026-07-10', 5000)]));
        $this->assertSame([1 => 9], TransferMatcher::propose($transfers, [$this->movement(9, '2026-07-10', 5000, 'ROSSI MARIO')]));
        $this->assertSame([], TransferMatcher::propose($transfers, [$this->movement(9, '2026-08-10', 5000, 'ROSSI MARIO')]));
    }

    public function test_a_movement_settles_one_transfer_only(): void
    {
        $matches = TransferMatcher::propose(
            [$this->transfer(2, '2026-06-11', 5000), $this->transfer(1, '2026-06-10', 5000)],
            [$this->movement(9, '2026-06-11', 5000)],
        );

        $this->assertSame([1 => 9], $matches);
    }

    private function transfer(int $id, string $day, int $cents): PendingTransfer
    {
        return new PendingTransfer($id, CarbonImmutable::parse($day), $cents, 'Mario Rossi');
    }

    private function movement(int $id, string $day, int $cents, string $text = 'VS DISP'): BankMovement
    {
        return new BankMovement($id, CarbonImmutable::parse($day), $cents, $text);
    }
}

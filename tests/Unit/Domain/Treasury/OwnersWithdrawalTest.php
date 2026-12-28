<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\OwnersWithdrawal;
use PHPUnit\Framework\TestCase;

class OwnersWithdrawalTest extends TestCase
{
    public function test_the_reserve_stops_at_what_is_missing(): void
    {
        // N = 50.000: D = 50.000 / 0,74 = 67.567,57; A = min(16.891,89; 10.000); P = 77.567,57 / 0,7118
        $required = $this->withdrawal()->required();

        $this->assertSame(['net' => 5000000, 'withholding' => 1756757, 'reserve' => 1000000, 'taxes' => 3140625, 'required' => 10897382], $required);
        $this->assertSame($required['required'], $required['net'] + $required['withholding'] + $required['reserve'] + $required['taxes']);
        $this->assertSame(0, $this->withdrawal(missingReserve: 0)->required()['reserve']);
        $this->assertSame(1689189, $this->withdrawal(missingReserve: 5000000)->required()['reserve']);
    }

    public function test_required_income_includes_vat_only_on_what_is_missing(): void
    {
        $withdrawal = new OwnersWithdrawal(1, 1200000, 2200, 0, 0, 0);

        // Servono 1.000 € al mese, ne avanzano 400: mancano 600 € più IVA
        $this->assertSame(1000000 + 73200, $withdrawal->requiredMonthlyIncome(1000000, 960000));
        $this->assertSame(1000000, $withdrawal->requiredMonthlyIncome(1000000, 900000));
    }

    public function test_the_inverse_gives_back_the_starting_amount(): void
    {
        foreach ([0, 1000000, 5000000] as $reserve) {
            $withdrawal = $this->withdrawal(missingReserve: $reserve);
            $this->assertEqualsWithDelta(2500000, $withdrawal->netPerOwnerFrom($withdrawal->required()['required']), 1);
        }

        $this->assertSame(0, $this->withdrawal()->netPerOwnerFrom(-100));
    }

    private function withdrawal(int $missingReserve = 1000000): OwnersWithdrawal
    {
        return new OwnersWithdrawal(2, 2500000, 2200, 2882, 2600, $missingReserve);
    }
}

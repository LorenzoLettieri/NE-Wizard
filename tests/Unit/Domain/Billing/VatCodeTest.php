<?php

namespace Tests\Unit\Domain\Billing;

use App\Domain\Billing\VatCode;
use PHPUnit\Framework\TestCase;

class VatCodeTest extends TestCase
{
    public function test_tax_is_rounded_to_the_cent(): void
    {
        $this->assertSame(22000, VatCode::taxCents(100000, '22'));
        $this->assertSame(733, VatCode::taxCents(3333, '22'));
        $this->assertSame(0, VatCode::taxCents(100000, 'N6.3'));
    }

    public function test_choices_are_those_of_the_client_in_the_same_order(): void
    {
        $this->assertSame(['22%', '10%', '4%', '0% N6.3 rev. charge subappalto', '0% N6.7 rev. charge comparto edile', '0% N2.2 non soggetta', '0% N4 esente'], array_values(VatCode::options()));
    }
}

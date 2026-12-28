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

    public function test_labels_unknown_codes_from_xml(): void
    {
        $this->assertSame('IVA 5%', VatCode::label('5'));
        $this->assertSame('IVA 0% - N3.5', VatCode::label('N3.5'));
        $this->assertSame('Più aliquote', VatCode::label(null));
    }
}

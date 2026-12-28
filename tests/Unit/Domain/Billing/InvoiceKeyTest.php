<?php

namespace Tests\Unit\Domain\Billing;

use App\Domain\Billing\InvoiceKey;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class InvoiceKeyTest extends TestCase
{
    public function test_issued_number_ignores_spaces_case_and_day(): void
    {
        $this->assertSame(
            InvoiceKey::issued(CarbonImmutable::parse('2026-01-10'), false, '135/A'),
            InvoiceKey::issued(CarbonImmutable::parse('2026-05-02'), false, '135 / a'),
        );
    }

    public function test_year_kind_and_supplier_are_part_of_the_key(): void
    {
        $date = CarbonImmutable::parse('2026-01-10');

        $this->assertNotSame(InvoiceKey::issued($date, false, '1'), InvoiceKey::issued($date, true, '1'));
        $this->assertNotSame(InvoiceKey::issued($date, false, '1'), InvoiceKey::issued($date->addYear(), false, '1'));
        $this->assertNotSame(InvoiceKey::received(1, $date, false, '1'), InvoiceKey::received(2, $date, false, '1'));
    }
}

<?php

namespace Tests\Unit\Domain\Billing;

use App\Domain\Billing\Cents;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CentsTest extends TestCase
{
    /** @return array<string, array{0: mixed, 1: int}> */
    public static function amounts(): array
    {
        return [
            'null' => [null, 0],
            'vuoto' => ['', 0],
            'intero' => [12, 1200],
            'stringa' => ['1234.50', 123450],
            'un decimale' => ['0.5', 50],
            'float che non si rappresenta' => [1.15, 115],
            'terzo decimale arrotondato' => ['2.675', 268],
            'negativo' => ['-10.01', -1001],
            'riporto sull\'intero' => ['0.999', 100],
        ];
    }

    #[DataProvider('amounts')]
    public function test_from(mixed $amount, int $cents): void
    {
        $this->assertSame($cents, Cents::from($amount));
    }

    public function test_rejects_text(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Cents::from('12,50');
    }

    public function test_to_decimal_and_format(): void
    {
        $this->assertSame('1234.05', Cents::toDecimal(123405));
        $this->assertSame('-0.50', Cents::toDecimal(-50));
        $this->assertSame('1.234,05 €', Cents::format(123405));
        $this->assertSame('-0,50 €', Cents::format(-50));
    }
}

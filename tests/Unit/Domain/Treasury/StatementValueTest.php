<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\StatementValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StatementValueTest extends TestCase
{
    #[DataProvider('amounts')]
    public function test_reads_amounts_as_banks_write_them(mixed $value, ?int $expected): void
    {
        $this->assertSame($expected, StatementValue::cents($value));
    }

    public static function amounts(): array
    {
        return [
            'italiano' => ['1.234,56', 123456],
            'inglese' => ['1,234.56', 123456],
            'solo migliaia' => ['1.234', 123400],
            'decimali con il punto' => ['1234.5', 123450],
            'valuta e spazi' => ['€ 1 234,50', 123450],
            'spazio unificatore' => ["1.000,00\u{00A0}€", 100000],
            'meno in coda' => ['50,00-', -5000],
            'meno tipografico' => ["\u{2212}50,00", -5000],
            'più' => ['+12,30', 1230],
            'numero di Excel' => [-1012.345, -101235],
            'arrotondamento' => [1.005, 101],
            'intero' => [100, 10000],
            'testo' => ['Totale', null],
            'solo segno' => ['-', null],
            'vuoto' => ['', null],
            'null' => [null, null],
        ];
    }

    #[DataProvider('days')]
    public function test_reads_dates(mixed $value, ?string $expected): void
    {
        $this->assertSame($expected, StatementValue::day($value));
    }

    public static function days(): array
    {
        return [
            'italiana' => ['05/03/2026', '2026-03-05'],
            'anno breve' => ['5.3.26', '2026-03-05'],
            'con ora' => ['05/03/2026 10:30', '2026-03-05'],
            'iso' => ['2026-03-05T00:00:00', '2026-03-05'],
            'seriale di Excel' => [46086, '2026-03-05'],
            'seriale con ora' => [46086.75, '2026-03-05'],
            'numero qualsiasi' => [150, null],
            'giorno inesistente' => ['31/02/2026', null],
            'testo' => ['Data', null],
            'null' => [null, null],
        ];
    }
}

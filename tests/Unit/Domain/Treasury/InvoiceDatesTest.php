<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\InvoiceDates;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InvoiceDatesTest extends TestCase
{
    /** @param  list<int>  $days */
    #[DataProvider('written')]
    public function test_it_reads_the_dates_written_in_the_description(string $description, array $days): void
    {
        $this->assertSame($days, (new InvoiceDates)->writtenDays($description, CarbonImmutable::parse('2026-12-10')));
    }

    public static function written(): array
    {
        return [
            'serie e data' => ['Da ROSSI; SALDO FT 135/A DEL 10.11.2026', [30]],
            'senza serie' => ['SALDO FATTURA 135 DEL 10/11/2026', [30]],
            'anno nel numero' => ['FT 135/2026 DEL 10-11-26', [30]],
            'due fatture' => ['FT 135/A 10/11/2026 E 136/A DEL 30/11/2026', [30, 10]],
            'data futura' => ['FT 135/A DEL 20/12/2026', []],
            'data di anni fa' => ['FT 135/A DEL 10/11/2019', []],
            'data senza fattura' => ['BONIFICO DEL 10/11/2026', []],
            'data inesistente' => ['FT 135/A DEL 31/02/2026', []],
        ];
    }

    public function test_it_estimates_a_missing_date_from_the_nearest_numbers(): void
    {
        $dates = new InvoiceDates([['100/A', CarbonImmutable::parse('2026-10-01')], ['2026/110', CarbonImmutable::parse('2026-10-21')]]);
        $paidOn = CarbonImmutable::parse('2026-11-20');

        // La 105 è a metà strada: 11 ottobre
        $this->assertSame([40], $dates->estimatedDays('Da ROSSI; FATTURA 105', $paidOn));
        $this->assertSame([40], $dates->estimatedDays('SALDO 105/A', $paidOn));
        $this->assertSame([50], $dates->estimatedDays('FT 90', $paidOn), 'prima della più bassa vale la data della prima');
        $this->assertSame([], $dates->estimatedDays('FT 120', $paidOn), 'dopo la più alta non si può sapere');
        $this->assertSame([], $dates->estimatedDays('ACCONTO LAVORI', $paidOn));

        $dates->learn('Da VERDI; FT 120/A DEL 31/10/2026', $paidOn);
        $this->assertSame([25], $dates->estimatedDays('FT 115', $paidOn));
    }
}

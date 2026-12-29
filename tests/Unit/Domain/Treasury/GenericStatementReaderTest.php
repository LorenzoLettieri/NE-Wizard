<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\ParsedStatement;
use App\Domain\Treasury\Pdf\GenericStatementReader;
use App\Domain\Treasury\Pdf\PdfDocument;
use App\Domain\Treasury\StatementLine;
use PHPUnit\Framework\TestCase;
use Tests\Support\PdfPages;

class GenericStatementReaderTest extends TestCase
{
    public function test_debit_and_credit_come_from_the_column(): void
    {
        $statement = $this->read((new PdfPages)->page()
            ->row(800, [40 => 'Data', 120 => 'Valuta', 200 => 'Descrizione', 400 => 'Dare', 480 => 'Avere', 550 => 'Saldo'])
            ->row(780, [200 => 'Saldo iniziale', 540 => '1.000,00'])
            ->row(760, [40 => '28/12', 120 => '28/12', 200 => 'Bonifico a', 390 => '100,00', 548 => '900,00'])
            ->row(750, [200 => 'Fornitore Esempio'])
            ->row(730, [40 => '05/01/2026', 120 => '05/01/2026', 200 => 'Incasso cliente', 478 => '50,00', 548 => '950,00'])
            ->row(710, [40 => 'Totale', 390 => '100,00', 478 => '50,00'])
            ->row(690, [200 => 'Saldo finale al 31/01/2026', 548 => '950,00']));

        // Un giorno senza anno dopo l'ultima data del documento è dell'anno prima
        $this->assertSame([['2025-12-28', 'Bonifico a Fornitore Esempio', -10000], ['2026-01-05', 'Incasso cliente', 5000]], $this->lines($statement));
        $this->assertSame([100000, 95000, '2026-01-31', 0], [$statement->openingCents, $statement->closingCents, $statement->closingOn, $statement->differenceCents()]);
        $this->assertFalse($statement->signsUnknown);
    }

    public function test_the_sign_can_be_written_apart_or_after_the_amount(): void
    {
        $statement = $this->read((new PdfPages)->page()
            ->row(800, [40 => 'Data', 200 => 'Descrizione', 480 => 'Importo'])
            ->row(780, [40 => '05/01/2026', 200 => 'Uno', 470 => '-', 480 => '1.200,50'])
            ->row(760, [40 => '06/01/2026', 200 => 'Due', 480 => '30,00-'])
            ->row(740, [40 => '07/01/2026', 200 => 'Tre', 480 => '10,00', 510 => '€']));

        $this->assertSame([-120050, -3000, 1000], array_map(fn (StatementLine $line) => $line->cents, $statement->lines));
        $this->assertFalse($statement->signsUnknown);
    }

    public function test_amounts_without_any_sign_need_a_choice(): void
    {
        $statement = $this->read((new PdfPages)->page()
            ->row(800, [40 => 'Data', 200 => 'Descrizione', 480 => 'Importo'])
            ->row(780, [40 => '05/01/2026', 200 => 'Uno', 480 => '20,00']));

        $this->assertTrue($statement->signsUnknown);
        $this->assertSame(-2000, $statement->asOutgoing(true)->lines[0]->cents);
        $this->assertSame(-2000, $statement->withFlipped([0])->lines[0]->cents);
    }

    public function test_scans_and_invalid_content(): void
    {
        $this->assertTrue((new PdfPages)->page()->row(800, [40 => 'Pagina 1'])->document()->isScan());
        $this->assertNull(PdfDocument::decode('{"format":"altro","words":[]}'));
        $this->assertNull(PdfDocument::decode('non è json'));
        $this->assertSame([], PdfDocument::fromWords([[1, 2, 3], 'x', [1, 'a', 2, 3, 4, 'testo'], [1, 0, 1, 2, 3, ['x']]])->lines);
    }

    private function read(PdfPages $pages): ParsedStatement
    {
        return GenericStatementReader::read($pages->document(), '2026-12-28');
    }

    private function lines(ParsedStatement $statement): array
    {
        return array_map(fn (StatementLine $line) => [$line->bookedOn, $line->description, $line->cents], $statement->lines);
    }
}

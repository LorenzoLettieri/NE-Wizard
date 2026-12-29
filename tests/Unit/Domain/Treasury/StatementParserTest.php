<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\ParsedStatement;
use App\Domain\Treasury\StatementColumns;
use App\Domain\Treasury\StatementLine;
use App\Domain\Treasury\StatementParser;
use PHPUnit\Framework\TestCase;

class StatementParserTest extends TestCase
{
    public function test_debit_and_credit_columns_with_balance_rows(): void
    {
        $statement = $this->parse([
            ['Banca di Prova', '', '', '', ''],
            ['Data contabile', 'Data valuta', 'Dare', 'Avere', 'Descrizione'],
            ['', '', '', '1.000,00', 'Saldo iniziale'],
            ['02/03/2026', '02/03/2026', '200,00', '', 'Pagamento fornitore'],
            ['05/03/2026', '05/03/2026', '', '500,00', 'Bonifico cliente'],
            ['', '', '', '1.300,00', 'Saldo finale al 31/03/2026'],
        ]);

        $this->assertSame([-20000, 50000], $this->cents($statement));
        $this->assertSame('Pagamento fornitore', $statement->lines[0]->description);
        $this->assertSame([100000, 130000, '2026-03-31'], [$statement->openingCents, $statement->closingCents, $statement->closingOn]);
        $this->assertSame(0, $statement->differenceCents());
        $this->assertSame(['2026-03-02', '2026-03-05'], [$statement->periodFrom(), $statement->periodTo()]);
    }

    public function test_difference_reveals_a_missing_row(): void
    {
        $statement = $this->parse([
            ['Data', 'Descrizione', 'Importo'],
            ['', 'Saldo iniziale', '100,00'],
            ['02/03/2026', 'Spesa', '-30,00'],
            ['', 'Saldo finale', '50,00'],
        ]);

        $this->assertSame(-2000, $statement->differenceCents());
    }

    public function test_running_balance_gives_opening_and_closing_when_newest_is_first(): void
    {
        $statement = $this->parse([
            ['Data operazione', 'Causale', 'Importo', 'Saldo'],
            ['10/03/2026', 'Terzo', '-50,00', '1.150,00'],
            ['05/03/2026', 'Secondo', '300,00', '1.200,00'],
            ['05/03/2026', 'Primo', '-100,00', '900,00'],
        ]);

        $this->assertSame([100000, 115000, '2026-03-10'], [$statement->openingCents, $statement->closingCents, $statement->closingOn]);
        $this->assertSame(0, $statement->differenceCents());
    }

    public function test_single_amount_with_sign_column(): void
    {
        $statement = $this->parse([
            ['Data', 'Dare/Avere', 'Importo', 'Descrizione'],
            ['02/03/2026', 'D', '30,00', 'Uscita'],
            ['03/03/2026', 'A', '40,00', 'Entrata'],
        ]);

        $this->assertSame([-3000, 4000], $this->cents($statement));
        $this->assertFalse($statement->signsUnknown);
    }

    public function test_all_positive_amounts_without_sign_are_uncertain(): void
    {
        $statement = $this->parse([
            ['Data', 'Importo', 'Descrizione'],
            ['02/03/2026', '30,00', 'Canone'],
            ['03/03/2026', '40,00', 'Commissioni'],
        ]);

        $this->assertTrue($statement->signsUnknown);
        $this->assertSame([-3000, 4000], $this->cents($statement->withChoices([], [0])));
        $this->assertSame([-4000], $this->cents($statement->withChoices([0], [1])));
    }

    public function test_all_positive_amounts_confirmed_by_balances_are_income(): void
    {
        $statement = $this->parse([
            ['Data', 'Importo', 'Saldo', 'Descrizione'],
            ['02/03/2026', '30,00', '130,00', 'Bonifico'],
            ['03/03/2026', '40,00', '170,00', 'Bonifico'],
        ]);

        $this->assertFalse($statement->signsUnknown);
    }

    public function test_a_movement_mentioning_a_balance_is_not_a_balance_row(): void
    {
        $statement = $this->parse([
            ['Data', 'Importo', 'Saldo', 'Descrizione'],
            ['02/03/2026', '-30,00', '70,00', 'Pagamento saldo finale fattura 12'],
            ['03/03/2026', '40,00', '110,00', 'Bonifico'],
        ]);

        $this->assertSame([-3000, 4000], $this->cents($statement));
    }

    public function test_excel_numbers_are_not_mistaken_for_dates(): void
    {
        $statement = $this->parse([
            ['Data', 'Descrizione', 'Importo'],
            [46086, 'Bonifico', 45000],
            [46087, 'Saldo contabile', 60000],
        ]);

        $this->assertSame([4500000], $this->cents($statement));
        $this->assertSame([6000000, '2026-03-06'], [$statement->closingCents, $statement->closingOn]);
    }

    public function test_technical_codes_are_removed_from_descriptions(): void
    {
        $statement = $this->parse([
            ['Data', 'Descrizione', 'Importo'],
            ['02/03/2026', 'Ordinante: CLIENTE PROVA SRL;  CF Ordinante: 123; Fatt 135/A; causale interna: 048', '10,00'],
        ]);

        $this->assertSame('Da CLIENTE PROVA SRL; Fatt 135/A', $statement->lines[0]->description);
    }

    public function test_columns_can_be_chosen_by_hand(): void
    {
        $rows = [['x', '02/03/2026', 'Spesa', '-30,00'], ['y', '03/03/2026', 'Altra', '-5,00']];

        $this->assertNull(StatementColumns::detect($rows));
        $statement = StatementParser::parse($rows, new StatementColumns(-1, 1, [2], amount: 3));

        $this->assertSame([-3000, -500], $this->cents($statement));
    }

    public function test_header_without_amounts_is_not_recognised(): void
    {
        $this->assertNull(StatementColumns::detect([['Data', 'Descrizione', 'Dare'], ['02/03/2026', 'x', '1,00']]));
    }

    private function parse(array $rows): ParsedStatement
    {
        $columns = StatementColumns::detect($rows);
        $this->assertNotNull($columns);

        return StatementParser::parse($rows, $columns);
    }

    /** @return list<int> */
    private function cents(ParsedStatement $statement): array
    {
        return array_map(fn (StatementLine $line) => $line->cents, $statement->lines);
    }
}

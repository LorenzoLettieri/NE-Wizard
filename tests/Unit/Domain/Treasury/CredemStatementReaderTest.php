<?php

namespace Tests\Unit\Domain\Treasury;

use App\Domain\Treasury\DetectedContact;
use App\Domain\Treasury\Pdf\CredemStatementReader;
use App\Domain\Treasury\StatementLine;
use PHPUnit\Framework\TestCase;
use Tests\Support\PdfPages;

class CredemStatementReaderTest extends TestCase
{
    private const IBAN = 'IT60X0542811101000000123456';

    public function test_reads_movements_and_balances_of_a_statement(): void
    {
        $statement = CredemStatementReader::read((new PdfPages)->credemStatement('31 marzo 2026', '1.000,00', '2.480,00', [
            ['05/03/2026', ['BONIFICO A CREDITO', 'CLIENTE PROVA SRL FATT 12/A', 'SALDO FATTURA 12/A DEL 10/01/2026', 'RIF. ABCDEFGH12345678'], '2.000,00', true],
            ['10/03/2026', ['DISPOSIZIONI TELEMATICHE', 'FORNITORE ESEMPIO SPA', 'FATTURA 7'], '500,00', false],
            ['27/03/2026', ['COMMISSIONI'], '20,00', false],
        ])->document());

        $this->assertSame([
            ['2026-03-05', 'Da CLIENTE PROVA SRL FATT 12/A; SALDO FATTURA 12/A DEL 10/01/2026', 200000],
            ['2026-03-10', 'VS DISP. TELEMATICHE DIFTT FORNITORE ESEMPIO SPA FATTURA 7', -50000],
            ['2026-03-27', 'COMMISSIONI', -2000],
        ], $this->lines($statement->lines));
        $this->assertSame([100000, 248000, '2026-03-31'], [$statement->openingCents, $statement->closingCents, $statement->closingOn]);
        $this->assertSame([[], []], [$statement->unbalancedSections(), $statement->sectionsAfterGap()]);
        // Il numero della fattura non fa parte del nome del cliente
        $this->assertSame([['CLIENTE PROVA SRL', 'cliente'], ['FORNITORE ESEMPIO SPA', 'fornitore']], $this->contacts($statement->contacts));
    }

    public function test_checks_every_statement_of_the_file_and_finds_the_missing_one(): void
    {
        $statement = CredemStatementReader::read((new PdfPages)
            ->credemStatement('30 giugno 2026', '900,00', '800,00', [['10/06/2026', ['F24'], '100,00', false]])
            ->credemStatement('31 marzo 2026', '1.000,00', '900,00', [['10/03/2026', ['F24'], '100,00', false]])
            ->credemStatement('31 dicembre 2026', '500,00', '450,00', [['10/12/2026', ['F24'], '60,00', false]])
            ->document());

        $this->assertSame(['2026-03-31', '2026-06-30', '2026-12-31'], array_column($statement->sections, 'closingOn'));
        $this->assertSame(['2026-12-31'], $statement->unbalancedSections());
        $this->assertSame(['2026-12-31'], $statement->sectionsAfterGap());
        $this->assertSame([], $statement->withFlipped([])->partialMonths);
    }

    public function test_a_statement_continues_on_the_next_page(): void
    {
        $statement = CredemStatementReader::read((new PdfPages)
            ->credemStatement('31 marzo 2026', '1.000,00', null, [['10/03/2026', ['F24'], '100,00', false]])
            ->credemStatement('31 marzo 2026', null, '850,00', [['12/03/2026', ['STIPENDI'], '50,00', false]])
            ->document());

        $this->assertCount(1, $statement->sections);
        $this->assertCount(2, $statement->lines);
        $this->assertSame([], $statement->unbalancedSections());
    }

    public function test_single_transfers_count_only_for_months_without_a_statement(): void
    {
        $pages = (new PdfPages)->credemStatement('31 marzo 2026', '1.000,00', '900,00', [['10/03/2026', ['F24'], '100,00', false]]);
        $this->receivedTransfer($pages, '15/03/2026');
        $this->receivedTransfer($pages, '08/04/2026');
        $this->paymentOrder($pages, '09/04/2026');
        $statement = CredemStatementReader::read($pages->document());

        $this->assertSame([
            ['2026-03-10', 'F24', -10000],
            ['2026-04-08', 'Da CLIENTE PROVA SRL; FATTURA 12/A DEL 10/01/2026', 120000],
            ['2026-04-09', 'VS DISP. TELEMATICHE DIFTT MARIO ROSSI COMPENSO APRILE', -70000],
            ['2026-04-09', 'COMMISSIONI BONIFICO', -100],
        ], $this->lines($statement->lines));
        $this->assertSame(['2026-04'], $statement->partialMonths);
        $this->assertSame([], $statement->unbalancedSections());

        $supplier = $statement->contacts[array_key_last($statement->contacts)];
        $this->assertSame(['MARIO ROSSI', 'fornitore', self::IBAN], [$supplier->name, $supplier->role, $supplier->iban]);
        $this->assertSame('VIA DI PROVA 1 ROMA', $statement->contacts[0]->address);
    }

    public function test_other_documents_are_left_to_the_generic_reader(): void
    {
        $this->assertNull(CredemStatementReader::read((new PdfPages)->page()->row(700, [40 => 'Banca Qualunque estratto conto'])->document()));
        $this->assertNull(CredemStatementReader::read((new PdfPages)->page()->row(700, [40 => 'CREDEM informativa contabile senza movimenti'])->document()));
    }

    private function receivedTransfer(PdfPages $pages, string $date): void
    {
        $pages->page()->row(800, [40 => 'CREDEM contabile'])
            ->row(780, [40 => 'DATA OPERAZIONE', 300 => 'IMPORTO ACCREDITATO'])
            ->row(768, [40 => $date, 300 => 'EUR'])
            ->row(740, [40 => 'BONIFICO SEPA', 400 => '1.200,00+'])
            ->row(720, [40 => 'RELATIVO A FATTURA 12/A'])
            ->row(710, [40 => 'DEL 10/01/2026'])
            ->row(690, [40 => 'ORDINATO DA CLIENTE PROVA SRL'])
            ->row(680, [40 => 'VIA DI PROVA 1 ROMA'])
            ->row(670, [40 => 'A FAVORE DI AZIENDA PROVA']);
    }

    private function paymentOrder(PdfPages $pages, string $date): void
    {
        $pages->page()->row(800, [40 => "CREDEM disposizioni di pagamento registrazione dell'operazione"])
            ->row(780, [40 => 'DATA'])
            ->row(768, [40 => $date])
            ->row(740, [40 => 'ADDEBITO BONIFICO', 300 => '700,00', 450 => $date])
            ->row(725, [40 => 'COMMISSIONI BONIFICO', 300 => '1,00', 450 => $date])
            ->row(700, [40 => 'BENEFICIARIO - DESCRIZIONE', 300 => 'MARIO ROSSI'])
            ->row(690, [300 => 'COMPENSO APRILE'])
            ->row(680, [300 => 'IBAN '.self::IBAN]);
    }

    /** @param  list<StatementLine>  $lines */
    private function lines(array $lines): array
    {
        return array_map(fn (StatementLine $line) => [$line->bookedOn, $line->description, $line->cents], $lines);
    }

    /** @param  list<DetectedContact>  $contacts */
    private function contacts(array $contacts): array
    {
        return array_map(fn (DetectedContact $contact) => [$contact->name, $contact->role], $contacts);
    }
}

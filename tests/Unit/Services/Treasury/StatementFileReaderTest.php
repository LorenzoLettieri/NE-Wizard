<?php

namespace Tests\Unit\Services\Treasury;

use App\Services\Billing\BillingException;
use App\Services\Treasury\StatementFileReader;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StatementFileReaderTest extends TestCase
{
    /** @var list<string> */
    private array $paths = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), array_filter($this->paths, is_file(...)));
        parent::tearDown();
    }

    #[DataProvider('separators')]
    public function test_finds_the_csv_separator(string $separator): void
    {
        $csv = implode("\r\n", array_map(fn (array $row) => implode($separator, $row), [
            ['Data', 'Descrizione', 'Importo'],
            ['02/03/2026', '"Pagamento '.$separator.' con separatore"', '"-1.234,56"'],
        ]));

        $this->assertSame([
            ['Data', 'Descrizione', 'Importo'],
            ['02/03/2026', "Pagamento {$separator} con separatore", '-1.234,56'],
        ], $this->read($csv));
    }

    public static function separators(): array
    {
        return ['punto e virgola' => [';'], 'tabulazione' => ["\t"], 'virgola' => [','], 'barra' => ['|']];
    }

    public function test_reads_the_encodings_used_by_banks(): void
    {
        $text = "Data;Causale;Importo\n02/03/2026;Società però;1,00\n";

        foreach ([$text, "\xEF\xBB\xBF".$text, mb_convert_encoding($text, 'Windows-1252', 'UTF-8'), "\xFF\xFE".mb_convert_encoding($text, 'UTF-16LE', 'UTF-8')] as $content) {
            $this->assertSame(['02/03/2026', 'Società però', '1,00'], $this->read($content)[1]);
        }
    }

    public function test_reads_excel_files_and_picks_the_sheet_with_movements(): void
    {
        foreach ([Xlsx::class, Xls::class] as $writer) {
            $spreadsheet = new Spreadsheet;
            $spreadsheet->getActiveSheet()->fromArray([['Informativa'], ['Testo'], ['Testo'], ['Testo']]);
            $spreadsheet->createSheet()->fromArray([['Data', 'Descrizione', 'Importo'], [46086, 'Bonifico', 10.5]]);
            $path = $this->path();
            (new $writer($spreadsheet))->save($path);

            $rows = (new StatementFileReader)->rows($path);

            $this->assertSame('Data', $rows[0][0]);
            $this->assertEquals([46086, 'Bonifico', 10.5], $rows[1]);
        }
    }

    public function test_formulas_are_never_calculated(): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray([['Data', 'Descrizione', 'Importo'], ['02/03/2026', '=1+1', '=2+2']]);
        $path = $this->path();
        $writer = new Xlsx($spreadsheet);
        $writer->setPreCalculateFormulas(false);
        $writer->save($path);

        $this->assertNotEquals(4, (new StatementFileReader)->rows($path)[1][2]);
    }

    public function test_reads_html_tables_saved_as_xls(): void
    {
        $rows = $this->read('<html><body><table><tr><th>Data</th><th>Descrizione</th><th>Importo</th></tr><tr><td>02/03/2026</td><td>Perch&eacute; <b>no</b></td><td>1,00</td></tr></table></body></html>');

        $this->assertSame(['02/03/2026', 'Perché no', '1,00'], $rows[1]);
    }

    public function test_unread_pdf_and_damaged_files_are_refused_with_a_clear_message(): void
    {
        // Un PDF arriva già letto dal browser: se arriva il file originale, la lettura non è riuscita
        $pdf = $this->path();
        file_put_contents($pdf, "%PDF-1.7\nabc");
        $attempts = [fn () => (new StatementFileReader)->pdf($pdf), fn () => $this->read("PK\x03\x04rotto")];

        foreach ($attempts as $attempt) {
            try {
                $attempt();
                $this->fail('File accettato');
            } catch (BillingException $exception) {
                $this->assertStringContainsString('Excel', $exception->getMessage());
            }
        }
    }

    private function read(string $content): array
    {
        $path = $this->path();
        file_put_contents($path, $content);

        return (new StatementFileReader)->rows($path);
    }

    private function path(): string
    {
        return $this->paths[] = (string) tempnam(sys_get_temp_dir(), 'conto');
    }
}

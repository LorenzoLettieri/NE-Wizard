<?php

namespace App\Services\Treasury;

use App\Domain\Treasury\Pdf\PdfDocument;
use App\Domain\Treasury\StatementColumns;
use App\Services\Billing\BillingException;
use DOMDocument;
use DOMElement;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xls;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use Throwable;

/**
 * Legge le righe di un estratto conto: CSV, XLS, XLSX e le tabelle HTML che alcune banche salvano come .xls.
 * Il tipo si ricava dal contenuto, non dall'estensione.
 */
final class StatementFileReader
{
    private const MAX_ROWS = 20000;

    private const MAX_COLUMNS = 60;

    /**
     * Il testo di un PDF, che il browser ha già estratto al posto del file.
     *
     * @return PdfDocument|null null se il file non è un PDF
     */
    public function pdf(string $path): ?PdfDocument
    {
        $head = (string) file_get_contents($path, length: 64);

        if (str_starts_with($head, '%PDF')) {
            throw new BillingException('Il browser non è riuscito a leggere questo PDF: ricarica la pagina e riprova, oppure scarica dalla banca il CSV o l\'Excel.');
        }

        if (! PdfDocument::isEncoded($head)) {
            return null;
        }

        $document = PdfDocument::decode((string) file_get_contents($path)) ?? throw new BillingException('Il PDF è troppo lungo o danneggiato: caricalo in più parti.');

        if ($document->isScan()) {
            throw new BillingException('Questo PDF è una scansione, cioè un\'immagine senza testo. Serve quello scaricato dal sito della banca.');
        }

        return $document;
    }

    /** @return list<list<mixed>> */
    public function rows(string $path): array
    {
        $head = (string) file_get_contents($path, length: 512);

        try {
            $rows = match (true) {
                str_starts_with($head, "PK\x03\x04") => $this->spreadsheet(new Xlsx, $path),
                str_starts_with($head, "\xD0\xCF\x11\xE0") => $this->spreadsheet(new Xls, $path),
                preg_match('/^(\xEF\xBB\xBF)?\s*</', $head) === 1 => $this->html((string) file_get_contents($path)),
                default => $this->csv((string) file_get_contents($path)),
            };
        } catch (BillingException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            throw new BillingException('Il file è danneggiato o non è un estratto conto in CSV o Excel.');
        }

        if (count($rows) > self::MAX_ROWS) {
            throw new BillingException(sprintf('Il file ha più di %s righe: scarica un periodo più breve.', number_format(self::MAX_ROWS, 0, ',', '.')));
        }

        return $rows;
    }

    /** @return list<list<mixed>> */
    private function spreadsheet(Xls|Xlsx $reader, string $path): array
    {
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new class(self::MAX_ROWS + 1) implements IReadFilter
        {
            public function __construct(private int $maxRow) {}

            public function readCell($columnAddress, $row, $worksheetName = ''): bool
            {
                return $row <= $this->maxRow;
            }
        });

        $spreadsheet = $reader->load($path);
        $best = [];

        try {
            foreach ($spreadsheet->getWorksheetIterator() as $sheet) {
                $rows = [];

                foreach ($sheet->getRowIterator() as $row) {
                    $values = [];
                    $cells = $row->getCellIterator();
                    $cells->setIterateOnlyExistingCells(false);

                    foreach ($cells as $cell) {
                        if (count($values) >= self::MAX_COLUMNS) {
                            break;
                        }

                        $values[] = $this->cellValue($cell);
                    }

                    $rows[] = $values;
                }

                // Il foglio giusto è quello con un'intestazione riconosciuta; a parità, il più lungo
                if ($best === [] || [StatementColumns::detect($rows) !== null, count($rows)] > [StatementColumns::detect($best) !== null, count($best)]) {
                    $best = $rows;
                }
            }
        } finally {
            $spreadsheet->disconnectWorksheets();
        }

        return $best;
    }

    /** Le formule non si ricalcolano mai: un file ricevuto potrebbe contenerne di indesiderate */
    private function cellValue(?Cell $cell): mixed
    {
        $value = $cell === null ? null : ($cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue());

        return $value instanceof RichText ? $value->getPlainText() : (is_string($value) ? trim($value) : $value);
    }

    /** @return list<list<string>> */
    private function html(string $content): array
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$this->toUtf8($content), LIBXML_NONET | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $rows = [];

        foreach ($document->getElementsByTagName('tr') as $tr) {
            $cells = array_filter(iterator_to_array($tr->childNodes), fn ($node) => $node instanceof DOMElement && in_array($node->tagName, ['td', 'th'], true));
            $rows[] = array_map(fn (DOMElement $cell) => trim((string) preg_replace('/\s+/u', ' ', $cell->textContent)), array_values($cells));
        }

        return $rows;
    }

    /** @return list<list<string>> */
    private function csv(string $content): array
    {
        $content = $this->toUtf8($content);
        $best = [];
        $bestScore = [-1, -1];

        foreach ([';', "\t", ',', '|'] as $separator) {
            $rows = $this->splitCsv($content, $separator);
            $score = [StatementColumns::detect($rows) !== null ? 1 : 0, max([0, ...array_map(count(...), $rows)])];

            if ($score > $bestScore) {
                [$best, $bestScore] = [$rows, $score];
            }
        }

        return $best;
    }

    /** @return list<list<string>> */
    private function splitCsv(string $content, string $separator): array
    {
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, $content);
        rewind($stream);
        $rows = [];

        while (($row = fgetcsv($stream, null, $separator, '"', '')) !== false && count($rows) <= self::MAX_ROWS) {
            $rows[] = array_map(fn (?string $cell) => trim((string) $cell), $row);
        }

        fclose($stream);

        return $rows;
    }

    private function toUtf8(string $content): string
    {
        if (str_starts_with($content, "\xFF\xFE")) {
            return mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
        }

        if (str_starts_with($content, "\xEF\xBB\xBF")) {
            return substr($content, 3);
        }

        return mb_check_encoding($content, 'UTF-8') ? $content : mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
    }
}

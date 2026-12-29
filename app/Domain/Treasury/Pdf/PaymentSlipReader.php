<?php

namespace App\Domain\Treasury\Pdf;

use App\Domain\Treasury\StatementValue;
use App\Support\Billing\Iban;

/**
 * Distinta di pagamento Credem: una tabella Causale | Beneficiario/Riferimenti | Avviso | Esito VOP | Importo
 * con uno o più bonifici.
 */
final class PaymentSlipReader
{
    private const TABLE_HEADER = '/^Causale .*Beneficiario .*Importo/';

    /** Righe che non fanno parte dei bonifici, compresa l'intestazione ripetuta a ogni pagina */
    private const OTHER_ROWS = '/^(TOTALE DISTINTA|Documento stampato|Coordinate bancarie di|Causale .*Beneficiario)/i';

    /** Il codice della causale SEPA attaccato all'IBAN, che non è parte del nome */
    private const PURPOSE_CODE = '/[A-Z]{3,4}IT[A-Z0-9]{1,2}/';

    /** @return list<ReceiptDraft>|null  null se il documento non è una distinta */
    public static function read(PdfDocument $document): ?array
    {
        $lines = $document->lines;
        $headerAt = null;

        foreach ($lines as $index => $line) {
            if (preg_match(self::TABLE_HEADER, $line->text()) === 1) {
                $headerAt = $index;
                break;
            }
        }

        if ($headerAt === null) {
            return null;
        }

        $left = fn (string $word): ?float => $lines[$headerAt]->first(fn (PdfWord $candidate) => str_starts_with($candidate->text, $word))?->left;
        $columns = array_map($left, ['beneficiary' => 'Beneficiario', 'notice' => 'Avviso', 'check' => 'Esito', 'amount' => 'Importo']);

        if (in_array(null, $columns, true)) {
            return null;
        }

        $rows = self::rows(array_slice($lines, $headerAt + 1), $columns['beneficiary'] - 4, $columns['notice'] - 4, $columns['check'] - 4, $columns['amount'] - 24);
        $label = fn (string $pattern) => self::label(array_slice($lines, 0, $headerAt), $pattern);
        $number = $label('/^Numero distinta:\s*(\d+)/i');
        $orderedOn = StatementValue::day($label('/^Data esecuzione:\s*(.+)/i'));
        $status = $label('/^Stato distinta:\s*(.+)/i');
        $orderingIban = Iban::find($label('/^IBAN:\s*(.+)/i'));
        $drafts = [];

        foreach ($rows as $index => $row) {
            $nameRows = self::nameRows($row['beneficiary']);

            $drafts[] = new ReceiptDraft(
                beneficiary: mb_substr((string) preg_replace('/,\s*/', ' ', implode(' ', array_slice($row['beneficiary'], 0, $nameRows))), 0, 255),
                iban: Iban::find((string) preg_replace('/Cod\. univoco.*/i', '', implode(' ', $row['details']))),
                cents: $row['cents'],
                orderedOn: $orderedOn,
                description: self::description(array_slice($row['beneficiary'], $nameRows)),
                // Ogni bonifico della distinta ha il suo riferimento: lo stesso numero sembrerebbe un doppione
                reference: $number === '' ? '' : $number.(count($rows) > 1 ? '/'.($index + 1) : ''),
                bankStatus: mb_substr($status, 0, 100),
                payeeCheck: implode(' ', $row['check']),
                orderingIban: $orderingIban,
            );
        }

        return $drafts;
    }

    /**
     * Ogni riga con un importo apre un bonifico; quelle dopo ne continuano le colonne.
     *
     * @param  list<PdfLine>  $lines
     * @return list<array{cents: ?int, details: list<string>, beneficiary: list<string>, check: list<string>}>
     */
    private static function rows(array $lines, float $beneficiaryLeft, float $noticeLeft, float $checkLeft, float $amountLeft): array
    {
        $rows = [];

        foreach ($lines as $line) {
            if (preg_match(self::OTHER_ROWS, $line->text()) === 1) {
                continue;
            }

            $amount = $line->first(fn (PdfWord $word) => $word->left >= $amountLeft && $word->isAmount());

            if ($amount !== null) {
                $rows[] = ['cents' => StatementValue::cents($amount->text), 'details' => [], 'beneficiary' => [], 'check' => []];
            }

            $current = array_key_last($rows);

            if ($current === null) {
                continue;
            }

            $cells = ['details' => [-INF, $beneficiaryLeft], 'beneficiary' => [$beneficiaryLeft, $noticeLeft], 'check' => [$checkLeft, $amountLeft]];

            foreach ($cells as $column => [$from, $to]) {
                $text = $line->textBetween($from, $to);

                if ($text !== '') {
                    $rows[$current][$column][] = $text;
                }
            }
        }

        return $rows;
    }

    /**
     * Quante righe della colonna sono il nome del beneficiario: un nome lungo va a capo, poi inizia la causale.
     *
     * @param  list<string>  $lines
     */
    private static function nameRows(array $lines): int
    {
        $isUpper = fn (string $text) => $text === mb_strtoupper($text);
        $count = 1;

        while ($count < 3 && isset($lines[$count])
            && preg_match('/^[\p{L}\' ]+$/u', $lines[$count]) === 1
            && preg_match(self::PURPOSE_CODE, $lines[$count]) !== 1
            && max(array_map(mb_strlen(...), explode(' ', $lines[$count]))) <= 10
            && $isUpper($lines[$count]) === $isUpper($lines[0])) {
            $count++;
        }

        return $count;
    }

    /**
     * La causale va a capo anche in mezzo a una parola: si riunisce senza spazio quando la riga è piena.
     *
     * @param  list<string>  $lines
     */
    private static function description(array $lines): string
    {
        $text = '';
        $previous = '';

        foreach ($lines as $line) {
            $isBroken = preg_match('/[-,]$/', $previous) === 1 || (! str_contains($previous, ' ') && mb_strlen($previous) >= 14);
            $text .= ($text === '' || $isBroken ? '' : ' ').$line;
            $previous = $line;
        }

        return mb_substr((string) preg_replace('/[-,.\s]+$/', '', $text), 0, 1000);
    }

    /** @param  list<PdfLine>  $lines */
    private static function label(array $lines, string $pattern): string
    {
        foreach ($lines as $line) {
            if (preg_match($pattern, $line->text(), $match) === 1) {
                return trim($match[1]);
            }
        }

        return '';
    }
}

<?php

namespace App\Domain\Treasury\Pdf;

use App\Domain\Treasury\ParsedStatement;
use App\Domain\Treasury\StatementLine;
use App\Domain\Treasury\StatementValue;

/**
 * Estratto conto in PDF di una banca qualunque: una tabella con data, descrizione e importi, in cui la
 * colonna si riconosce dalla posizione dell'intestazione.
 */
final class GenericStatementReader
{
    private const MAX_DESCRIPTION = 300;

    private const BALANCE = '/\bsaldo\s+(contabile\s+)?(iniziale|precedente|di apertura|finale|di chiusura|contabile|al\b)/iu';

    /** @var array{debit?: PdfWord, credit?: PdfWord, amount?: PdfWord, balance?: ?PdfWord} */
    private array $columns = [];

    /** @var list<array{day: string, text: string, cents: ?int, signed: bool}> */
    private array $movements = [];

    /** Il movimento a cui può appartenere la riga successiva, con la sua ultima posizione */
    private ?int $current = null;

    private int $page = 0;

    private float $y = 0;

    private ?int $opening = null;

    private ?int $closing = null;

    private ?string $closingOn = null;

    /** Anno più recente scritto nel documento e ultima data completa: servono per le date senza anno */
    private readonly int $year;

    private readonly ?string $lastDate;

    private function __construct(string $text, string $today)
    {
        preg_match_all('/\b\d{1,2}[\/.\-]\d{1,2}[\/.\-]20\d\d\b/', $text, $matches);
        $dates = array_filter(array_map(StatementValue::day(...), $matches[0]));
        $this->lastDate = $dates === [] ? null : max($dates);
        $this->year = (int) substr($this->lastDate ?? $today, 0, 4);
    }

    public static function read(PdfDocument $document, string $today): ParsedStatement
    {
        $reader = new self($document->text(), $today);

        foreach ($document->lines as $line) {
            $reader->readLine($line);
        }

        return $reader->statement();
    }

    private function readLine(PdfLine $line): void
    {
        $text = $line->text();
        $amounts = self::trailingAmounts($line);

        if ($amounts === [] && $this->readHeader($line, $text)) {
            $this->current = null;

            return;
        }

        if ($amounts !== [] && preg_match(self::BALANCE, $text, $match) === 1) {
            $this->readBalance($line, $amounts, mb_strtolower($match[2]));
            $this->current = null;

            return;
        }

        if (preg_match('/^\s*(totale|totali|riporto|a riportare|pagina|pag\.)(\s|$)/iu', $text) === 1) {
            $this->current = null;

            return;
        }

        $day = $this->day($line->words[0]);

        if ($day !== null) {
            $this->startMovement($line, $day, $amounts);
        } elseif ($this->current !== null && $this->page === $line->page && $this->y - $line->y < $line->height * 2.4) {
            $this->continueMovement($line, $amounts);
        } else {
            $this->current = null;
        }
    }

    private function readHeader(PdfLine $line, string $text): bool
    {
        $find = fn (string $pattern) => $line->first(fn (PdfWord $word) => preg_match($pattern, $word->text) === 1);
        $debit = $find('/^(dare|addebit[oi]|uscit[ae])$/i');
        $credit = $find('/^(avere|accredit[oi]|entrat[ae])$/i');
        $amount = $find('/^import[oi]$/i');
        $balance = $find('/^saldo$/i');

        if ($debit !== null && $credit !== null && count($line->words) < 16) {
            $this->columns = ['debit' => $debit, 'credit' => $credit, 'balance' => $balance];

            return true;
        }

        if ($amount !== null && preg_match('/data|descrizione|causale|valuta/i', $text) === 1) {
            $this->columns = ['amount' => $amount, 'balance' => $balance];

            return true;
        }

        return false;
    }

    /** @param  list<PdfWord>  $amounts */
    private function readBalance(PdfLine $line, array $amounts, string $kind): void
    {
        $word = $amounts[array_key_last($amounts)];
        $value = (int) StatementValue::cents($word->text);

        // Un saldo stampato nella colonna del dare è negativo anche senza il segno
        if (isset($this->columns['debit']) && $this->nearestColumn($word) === 'debit') {
            $value = -abs($value);
        }

        $isOpening = in_array($kind, ['iniziale', 'precedente', 'di apertura'], true);
        $isClosing = in_array($kind, ['finale', 'di chiusura'], true);

        if ($isOpening || (! $isClosing && $this->movements === [] && $this->opening === null)) {
            $this->opening ??= $value;

            return;
        }

        $this->closing = $value;

        foreach ($line->words as $candidate) {
            $this->closingOn = $this->day($candidate) ?? $this->closingOn;
        }
    }

    /** @param  list<PdfWord>  $amounts */
    private function startMovement(PdfLine $line, string $day, array $amounts): void
    {
        $first = 1;

        // Dopo la data contabile può esserci quella della valuta
        while (isset($line->words[$first]) && $this->day($line->words[$first]) !== null) {
            $first++;
        }

        $description = array_slice($line->words, $first, max(count($line->words) - $first - count($amounts), 0));
        [$cents, $signed] = $this->value($amounts);
        $this->movements[] = ['day' => $day, 'text' => self::join($description), 'cents' => $cents, 'signed' => $signed];
        $this->current = array_key_last($this->movements);
        $this->page = $line->page;
        $this->y = $line->y;
    }

    /** @param  list<PdfWord>  $amounts */
    private function continueMovement(PdfLine $line, array $amounts): void
    {
        $movement = &$this->movements[$this->current];

        if ($amounts !== [] && $movement['cents'] === null) {
            [$movement['cents'], $movement['signed']] = $this->value($amounts);
        }

        $description = array_slice($line->words, 0, count($line->words) - ($movement['cents'] === null ? 0 : count($amounts)));
        $movement['text'] .= ' '.self::join($description);
        $this->y = $line->y;
    }

    /**
     * L'importo con il segno che dà la colonna, oppure con quello scritto.
     *
     * @param  list<PdfWord>  $amounts
     * @return array{?int, bool} centesimi e se il segno è certo
     */
    private function value(array $amounts): array
    {
        if ($amounts === []) {
            return [null, true];
        }

        if (isset($this->columns['debit'])) {
            foreach ($amounts as $word) {
                $column = $this->nearestColumn($word);
                $cents = abs((int) StatementValue::cents($word->text));

                if ($column !== 'balance' && $cents !== 0) {
                    return [$column === 'debit' ? -$cents : $cents, true];
                }
            }

            return [null, true];
        }

        $word = $amounts[0];

        if (isset($this->columns['amount'])) {
            foreach ($amounts as $candidate) {
                if (self::distance($candidate, $this->columns['amount']) < self::distance($word, $this->columns['amount'])) {
                    $word = $candidate;
                }
            }
        }

        return [StatementValue::cents($word->text), preg_match('/[+-]/', $word->text) === 1];
    }

    private function nearestColumn(PdfWord $word): string
    {
        $columns = array_filter($this->columns);
        uasort($columns, fn (PdfWord $a, PdfWord $b) => self::distance($word, $a) <=> self::distance($word, $b));

        return (string) array_key_first($columns);
    }

    /** Gli importi sono allineati a destra, al centro o a sinistra della loro intestazione: conta l'allineamento migliore */
    private static function distance(PdfWord $word, PdfWord $column): float
    {
        return min(
            abs($word->right - $column->right),
            abs(($word->left + $word->right) / 2 - ($column->left + $column->right) / 2),
            abs($word->left - $column->left),
        );
    }

    private function day(PdfWord $word): ?string
    {
        if (! $word->isDate()) {
            return null;
        }

        if (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})$/', $word->text, $parts) !== 1) {
            return StatementValue::day($word->text);
        }

        $day = StatementValue::day("{$parts[1]}/{$parts[2]}/{$this->year}");

        // A cavallo d'anno: un "28/12" in un documento che arriva al 31/01 è dell'anno prima
        return $day !== null && $this->lastDate !== null && $day > $this->lastDate
            ? StatementValue::day("{$parts[1]}/{$parts[2]}/".($this->year - 1))
            : $day;
    }

    private function statement(): ParsedStatement
    {
        $movements = array_values(array_filter($this->movements, fn (array $movement) => (int) $movement['cents'] !== 0));
        $lines = array_map(fn (array $movement) => new StatementLine(
            $movement['day'],
            mb_substr(trim((string) preg_replace('/\s+/u', ' ', $movement['text'])), 0, self::MAX_DESCRIPTION),
            $movement['cents'],
        ), $movements);

        $statement = new ParsedStatement($lines, $this->opening, $this->closing, $this->closingOn);
        // Con i saldi che tornano non c'è dubbio sui segni, anche se il file non li scrive
        $signsUnknown = $lines !== [] && array_filter(array_column($movements, 'signed')) === [] && $statement->differenceCents() !== 0;

        return new ParsedStatement($lines, $this->opening, $this->closing, $this->closing === null ? null : ($this->closingOn ?? $statement->periodTo()), $signsUnknown);
    }

    /** @return list<PdfWord> */
    private static function trailingAmounts(PdfLine $line): array
    {
        $amounts = [];

        foreach (array_reverse($line->words) as $word) {
            if (! $word->isAmount()) {
                break;
            }

            array_unshift($amounts, $word);
        }

        return $amounts;
    }

    /** @param  list<PdfWord>  $words */
    private static function join(array $words): string
    {
        return implode(' ', array_map(fn (PdfWord $word) => $word->text, $words));
    }
}

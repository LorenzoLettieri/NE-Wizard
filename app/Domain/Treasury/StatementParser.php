<?php

namespace App\Domain\Treasury;

/**
 * Trasforma le righe di un foglio o di un CSV in movimenti e saldi.
 */
final class StatementParser
{
    private const BALANCE_ROW = '/saldo\s+(contabile\s+|liquido\s+)?(iniziale|precedente|di apertura|finale|di chiusura|contabile|liquido|al\b)/iu';

    private const MAX_DESCRIPTION = 1000;

    /** @param  list<list<mixed>>  $rows */
    public static function parse(array $rows, StatementColumns $columns): ParsedStatement
    {
        $lines = [];
        $opening = $closing = $closingOn = null;

        foreach ($rows as $index => $row) {
            if ($index === $columns->headerRow) {
                continue;
            }

            $isBody = $index > $columns->headerRow;
            $day = $isBody ? StatementValue::day($row[$columns->date] ?? null) : null;
            $cents = $day === null ? null : self::amount($row, $columns);
            $text = implode(' ', array_filter($row, is_string(...)));
            $balance = $columns->balance === null ? null : StatementValue::cents($row[$columns->balance] ?? null);

            // Un movimento vero può contenere la parola "saldo" nella causale: si riconosce perché ha un saldo progressivo
            $isMovement = $day !== null && $cents !== null && $cents !== 0 && $balance !== null;

            if (! $isMovement && preg_match(self::BALANCE_ROW, $text, $match) === 1) {
                $value = self::balanceValue($row, $columns, $isBody, $text);

                if ($value === null) {
                    continue;
                }

                if (preg_match('/iniziale|precedente|apertura/iu', $match[0]) === 1) {
                    $opening ??= $value;
                } else {
                    $closing = $value;
                    $written = preg_match('/\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}/', $text, $date) === 1 ? StatementValue::day($date[0]) : null;
                    $closingOn = $written ?? $day ?? $closingOn;
                }

                continue;
            }

            if ($day !== null && $cents !== null && $cents !== 0) {
                $lines[] = new StatementLine($day, self::description($row, $columns, $text), $cents, $balance);
            }
        }

        [$opening, $closing, $closingOn] = self::balancesFromLines($lines, $opening, $closing, $closingOn);

        $signsUnknown = $lines !== [] && ! $columns->hasDebitAndCredit() && $columns->sign === null
            && min(array_map(fn (StatementLine $line) => $line->cents, $lines)) > 0
            // Con i saldi che tornano non c'è dubbio: sono davvero tutte entrate
            && (new ParsedStatement($lines, $opening, $closing))->differenceCents() !== 0;

        $statement = new ParsedStatement($lines, $opening, $closing, $closingOn, $signsUnknown);

        return $closing !== null && $closingOn === null
            ? new ParsedStatement($lines, $opening, $closing, $statement->periodTo(), $signsUnknown)
            : $statement;
    }

    /** @param  list<mixed>  $row */
    private static function amount(array $row, StatementColumns $columns): ?int
    {
        if ($columns->hasDebitAndCredit()) {
            $debit = StatementValue::cents($row[$columns->debit] ?? null);
            $credit = StatementValue::cents($row[$columns->credit] ?? null);

            return match (true) {
                (bool) $debit => -abs($debit),
                (bool) $credit => abs($credit),
                default => null,
            };
        }

        $cents = StatementValue::cents($row[$columns->amount] ?? null);

        if ($cents !== null && $columns->sign !== null) {
            $sign = trim((string) ($row[$columns->sign] ?? ''));

            return abs($cents) * (preg_match('/^(d|-|u|add)/i', $sign) === 1 ? -1 : 1);
        }

        return $cents;
    }

    /**
     * Il valore di una riga di saldo: l'ultimo importo della riga, oppure quello scritto nel testo.
     *
     * @param  list<mixed>  $row
     */
    private static function balanceValue(array $row, StatementColumns $columns, bool $isBody, string $text): ?int
    {
        $numbers = count(array_filter($row, fn (mixed $cell) => is_int($cell) || is_float($cell)));
        $amounts = [$columns->debit, $columns->credit, $columns->amount, $columns->balance];
        $value = null;

        foreach ($row as $position => $cell) {
            // Per Excel una data è un numero come gli altri: fuori dalle colonne degli importi si scarta
            $isDate = ($position === $columns->date && $isBody)
                || (! in_array($position, $amounts, true) && is_numeric($cell) && ! is_string($cell) && $numbers > 1 && floor($cell) == $cell && StatementValue::day($cell) !== null);

            if (! $isDate) {
                $value = StatementValue::cents($cell) ?? $value;
            }
        }

        if ($value === null && preg_match('/([+-]?[\d.]+,\d\d)/', $text, $match) === 1) {
            $value = StatementValue::cents($match[1]);
        }

        return $value;
    }

    /** @param  list<mixed>  $row */
    private static function description(array $row, StatementColumns $columns, string $text): string
    {
        $parts = array_map(fn (int $position) => trim(is_scalar($row[$position] ?? null) ? (string) $row[$position] : ''), $columns->description);
        $parts = array_values(array_unique(array_filter($parts, fn (string $part) => $part !== '')));

        return self::clean($parts === [] ? $text : implode(' ', $parts));
    }

    /** Toglie i codici tecnici che la banca ripete su ogni riga e che non aiutano a riconoscere il movimento */
    private static function clean(string $text): string
    {
        $text = (string) preg_replace([
            '/;?\s*causale interna:.*$/iu',
            '/^rif\. banca:[^;]*;\s*/iu',
            '/ulteriori descrizioni:\s*/iu',
            '/CF Ordinante:[^;]*;\s*/iu',
            '/data ordine:[^;]*;\s*/iu',
            '/^Ordinante:\s*/iu',
            '/\s+/u',
        ], ['', '', '', '', '', 'Da ', ' '], $text);

        return mb_substr(trim($text), 0, self::MAX_DESCRIPTION);
    }

    /**
     * Ricava i saldi dal progressivo scritto accanto ai movimenti, in qualunque ordine siano.
     *
     * @param  list<StatementLine>  $lines
     * @return array{?int, ?int, ?string}
     */
    private static function balancesFromLines(array $lines, ?int $opening, ?int $closing, ?string $closingOn): array
    {
        $balances = array_map(fn (StatementLine $line) => $line->balanceCents, $lines);

        if ($lines === [] || in_array(null, $balances, true)) {
            return [$opening, $closing, $closingOn];
        }

        $ascending = $descending = 0;

        for ($i = 1; $i < count($lines); $i++) {
            $ascending += $balances[$i] - $balances[$i - 1] === $lines[$i]->cents ? 1 : 0;
            $descending += $balances[$i - 1] - $balances[$i] === $lines[$i - 1]->cents ? 1 : 0;
        }

        $last = $lines[array_key_last($lines)];
        $isAscending = $ascending === $descending ? $lines[0]->bookedOn <= $last->bookedOn : $ascending > $descending;
        [$first, $last] = $isAscending ? [$lines[0], $last] : [$last, $lines[0]];

        if ($closing === null) {
            $closing = $last->balanceCents;
            $closingOn = $last->bookedOn;
        }

        return [$opening ?? $first->balanceCents - $first->cents, $closing, $closingOn];
    }
}

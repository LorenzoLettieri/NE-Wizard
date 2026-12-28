<?php

namespace App\Domain\Treasury;

/**
 * In quali colonne del file stanno data, descrizione e importi. Le riconosce dall'intestazione,
 * oppure le indica l'utente.
 */
final readonly class StatementColumns
{
    private const HEADER_ROWS = 60;

    /** @param  list<int>  $description */
    public function __construct(
        /** -1 quando il file non ha intestazione */
        public int $headerRow,
        public int $date,
        public array $description = [],
        public ?int $debit = null,
        public ?int $credit = null,
        public ?int $amount = null,
        public ?int $sign = null,
        public ?int $balance = null,
    ) {}

    /** Servono almeno la data e l'importo, oppure dare e avere in due colonne diverse */
    public function isComplete(): bool
    {
        return $this->hasDebitAndCredit() || $this->amount !== null;
    }

    public function hasDebitAndCredit(): bool
    {
        return $this->debit !== null && $this->credit !== null && $this->debit !== $this->credit;
    }

    /** @param  list<list<mixed>>  $rows */
    public static function detect(array $rows): ?self
    {
        foreach (array_slice($rows, 0, self::HEADER_ROWS) as $index => $row) {
            $columns = self::fromHeader($index, array_values($row));

            if ($columns !== null) {
                return $columns;
            }
        }

        return null;
    }

    /** @param  list<mixed>  $row */
    private static function fromHeader(int $index, array $row): ?self
    {
        $cells = array_map(fn (mixed $cell) => mb_strtolower(trim(is_scalar($cell) ? (string) $cell : '')), $row);

        $find = function (string ...$patterns) use ($cells): ?int {
            foreach ($patterns as $pattern) {
                foreach ($cells as $position => $cell) {
                    // Un'intestazione è breve: oltre è una frase introduttiva del file
                    if (mb_strlen($cell) < 45 && preg_match($pattern, $cell) === 1) {
                        return $position;
                    }
                }
            }

            return null;
        };

        $date = $find('/^data.*(contab|operaz|regist|movim)/u', '/^data(?!.*valuta)/u', '/^data|contabile$/u');
        $debit = $find('/\bdare\b|addebit|uscit/u');
        $credit = $find('/\bavere\b|accredit|entrat/u');
        $sign = $find('/^segno|^d\/a$|^dare\/avere$/u');

        // "Dare/Avere" in una sola colonna è il segno, non due importi
        if ($sign !== null && $debit === $credit) {
            $debit = $credit = null;
        }

        if ($date === null) {
            return null;
        }

        $columns = new self(
            headerRow: $index,
            date: $date,
            description: self::descriptionColumns($cells, $date),
            debit: $debit,
            credit: $credit,
            amount: $find('/^import|ammontare|^movimento/u'),
            sign: $sign,
            balance: $find('/saldo/u'),
        );

        return $columns->isComplete() ? $columns : null;
    }

    /**
     * @param  list<string>  $cells
     * @return list<int>
     */
    private static function descriptionColumns(array $cells, int $date): array
    {
        $columns = [];

        foreach ($cells as $position => $cell) {
            if (preg_match('/^descri/u', $cell) === 1) {
                return [$position];
            }

            if ($position !== $date && preg_match('/descri|causale|dettagl|benefic|ordinant|^operazione|note|tipolog/u', $cell) === 1 && preg_match('/abi|codice/u', $cell) !== 1) {
                $columns[] = $position;
            }
        }

        return $columns;
    }
}

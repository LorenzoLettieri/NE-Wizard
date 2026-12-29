<?php

namespace Tests\Support;

use App\Domain\Treasury\Pdf\PdfDocument;

/**
 * Compone pagine di PDF inventate, con le parole nelle posizioni in cui le stampa la banca.
 */
final class PdfPages
{
    /** @var list<array{int, float, float, float, float, string}> */
    private array $words = [];

    private int $page = 1;

    /** Larghezza media di un carattere e altezza del testo, in punti */
    private const CHAR = 4.0;

    private const HEIGHT = 8.0;

    public function page(): self
    {
        $this->page = $this->words === [] ? 1 : $this->page + 1;

        return $this;
    }

    /** @param  array<int, string>  $cells  posizione a sinistra => testo */
    public function row(float $y, array $cells): self
    {
        foreach ($cells as $left => $text) {
            foreach (explode(' ', $text) as $word) {
                $right = $left + mb_strlen($word) * self::CHAR;
                $this->words[] = [$this->page, (float) $left, (float) $right, $y, self::HEIGHT, $word];
                $left = $right + self::CHAR;
            }
        }

        return $this;
    }

    public function document(): PdfDocument
    {
        return PdfDocument::fromWords($this->words);
    }

    public function json(): string
    {
        return (string) json_encode(['format' => PdfDocument::FORMAT, 'words' => $this->words]);
    }

    /**
     * Una pagina di estratto conto Credem.
     *
     * @param  list<array{string, list<string>, string, bool}>  $movements  data, righe della descrizione, importo, se è un'entrata
     */
    public function credemStatement(string $closingDate, ?string $opening, ?string $closing, array $movements): self
    {
        $this->page()->row(800, [40 => 'CREDEM Credito Emiliano S.p.A.'])->row(785, [40 => 'ESTRATTO CONTO al '.$closingDate]);
        $this->row(760, [40 => 'DATA CONTABILE', 110 => 'DATA VALUTA', 200 => 'DESCRIZIONE OPERAZIONE', 420 => 'IMPORTO A DEBITO', 500 => 'IMPORTO A CREDITO']);
        $y = 740;

        if ($opening !== null) {
            $this->row($y, [200 => 'SALDO PRECEDENTE', 520 => $opening]);
        }

        foreach ($movements as [$date, $lines, $amount, $isIncome]) {
            // La data sta a metà altezza della descrizione, che va a capo ogni 9 punti
            $top = $y - 30;
            $middle = $top - (count($lines) - 1) * 9 / 2;
            $this->row($middle, [40 => $date, 110 => $date, ($isIncome ? 560 : 430) => $amount]);

            foreach ($lines as $index => $line) {
                $this->row($top - $index * 9, [200 => $line]);
            }

            $y = $top - (count($lines) - 1) * 9;
        }

        return $closing === null ? $this : $this->row($y - 40, [200 => 'SALDO FINE PERIODO', 520 => $closing]);
    }
}

<?php

namespace App\Domain\Treasury\Pdf;

use App\Domain\Treasury\DetectedContact;
use App\Domain\Treasury\ParsedStatement;
use App\Domain\Treasury\StatementLine;
use App\Domain\Treasury\StatementSection;
use App\Domain\Treasury\StatementValue;
use App\Support\Billing\Iban;

/**
 * PDF scaricato da Mybox Credem. Lo stesso file può contenere più estratti conto con i loro saldi,
 * le contabili dei bonifici ricevuti e le disposizioni di pagamento.
 */
final class CredemStatementReader
{
    private const MAX_DESCRIPTION = 300;

    /** Le date e gli importi della stessa riga possono essere stampati a un paio di punti di distanza */
    private const SAME_ROW = 2.5;

    /** Le righe della descrizione di un movimento distano meno di quelle tra due movimenti */
    private const SAME_BLOCK = 11.2;

    /** @var array<string, array{opening: ?int, closing: ?int, lines: list<StatementLine>}>  data di chiusura => estratto conto */
    private array $sections = [];

    /** @var list<StatementLine> bonifici presi dalle singole contabili */
    private array $singles = [];

    /** @var list<DetectedContact> */
    private array $contacts = [];

    private function __construct() {}

    /** @return ParsedStatement|null  null se non è un documento Credem riconosciuto */
    public static function read(PdfDocument $document): ?ParsedStatement
    {
        $text = $document->text();

        if (preg_match('/credem|credito emiliano/i', $text) !== 1 || preg_match('/estratto conto|contabile|disposizioni di pagamento/i', $text) !== 1) {
            return null;
        }

        $reader = new self;

        foreach ($document->pages() as $lines) {
            $reader->readPage($lines);
        }

        return $reader->statement();
    }

    /** @param  list<PdfLine>  $lines */
    private function readPage(array $lines): void
    {
        $text = implode("\n", array_map(fn (PdfLine $line) => $line->text(), $lines));

        if (preg_match('/estratto conto/i', $text) === 1 && preg_match('/informativa riepilogativa/i', $text) !== 1) {
            $closingOn = ItalianMonth::closingDate($text);

            if ($closingOn !== null) {
                $this->readStatementPage($lines, $closingOn);
            }
        } elseif (str_contains($text, 'IMPORTO ACCREDITATO')) {
            $this->readReceivedTransfer($lines);
        } elseif (preg_match('/registrazione dell[\'’]operazione/iu', $text) === 1) {
            $this->readPaymentOrder($lines);
        }
    }

    /** @param  list<PdfLine>  $lines */
    private function readStatementPage(array $lines, string $closingOn): void
    {
        $this->sections[$closingOn] ??= ['opening' => null, 'closing' => null, 'lines' => []];

        foreach ($lines as $line) {
            $amount = $line->last(fn (PdfWord $word) => $word->isAmount());

            if ($amount !== null && preg_match('/^SALDO (PRECEDENTE|FINE PERIODO)/', $line->text(), $match) === 1) {
                $this->sections[$closingOn][$match[1] === 'PRECEDENTE' ? 'opening' : 'closing'] = StatementValue::cents($amount->text);
            }
        }

        $header = self::firstLine($lines, '/^DATA CONTABILE DATA VALUTA DESCRIZIONE OPERAZIONE/');
        $description = $header?->first(fn (PdfWord $word) => $word->text === 'DESCRIZIONE');
        $amounts = $header?->first(fn (PdfWord $word) => $word->text === 'IMPORTO');
        $credit = $header?->last(fn (PdfWord $word) => $word->text === 'CREDITO');

        // Senza la tabella dei movimenti restano i saldi: se mancano righe, i conti non tornano e l'utente lo vede
        if ($description === null || $amounts === null || $credit === null) {
            return;
        }

        $descriptionLeft = $description->left - 4;
        $amountsLeft = $amounts->left - 6;
        $words = array_values(array_filter(array_merge(...array_map(fn (PdfLine $line) => $line->words, $lines)), fn (PdfWord $word) => $word->y < $header->y - 2));
        $blocks = self::descriptionBlocks(array_filter($words, fn (PdfWord $word) => $word->left >= $descriptionLeft && $word->left < $amountsLeft));

        $dates = array_filter($words, fn (PdfWord $word) => $word->left < $descriptionLeft - 60 && $word->isDate());

        foreach ($dates as $date) {
            // Sulla stessa riga la prima data è quella contabile, la seconda è la valuta
            $isValueDate = array_filter($dates, fn (PdfWord $other) => $other->left < $date->left && abs($other->y - $date->y) < self::SAME_ROW) !== [];
            $day = $isValueDate ? null : StatementValue::day($date->text);
            $amount = null;

            foreach ($day === null ? [] : $words as $word) {
                if ($word->left >= $amountsLeft && $word->isAmount() && abs($word->y - $date->y) < self::SAME_ROW) {
                    $amount = $word;
                    break;
                }
            }

            $cents = $amount === null ? null : StatementValue::cents($amount->text);

            if ($day === null || $cents === null || $cents === 0) {
                continue;
            }

            $this->sections[$closingOn]['lines'][] = new StatementLine(
                $day,
                $this->movementDescription(self::blockNear($blocks, $date->y)),
                // Dare e avere si distinguono solo dalla colonna in cui è stampato l'importo
                abs($cents) * ($amount->right > $credit->left ? 1 : -1),
                section: $closingOn,
            );
        }
    }

    /**
     * Raccoglie le righe della descrizione in blocchi, uno per movimento.
     *
     * @param  array<int, PdfWord>  $words
     * @return list<array{top: float, bottom: float, lines: list<string>}>
     */
    private static function descriptionBlocks(array $words): array
    {
        usort($words, fn (PdfWord $a, PdfWord $b) => [$b->y, $a->left] <=> [$a->y, $b->left]);
        $rows = [];

        foreach ($words as $word) {
            $last = array_key_last($rows);

            if ($last !== null && abs($rows[$last][0]->y - $word->y) < self::SAME_ROW) {
                $rows[$last][] = $word;
            } else {
                $rows[] = [$word];
            }
        }

        $blocks = [];

        foreach ($rows as $row) {
            $y = $row[0]->y;
            usort($row, fn (PdfWord $a, PdfWord $b) => $a->left <=> $b->left);
            $text = implode(' ', array_map(fn (PdfWord $word) => $word->text, $row));
            $last = array_key_last($blocks);

            if ($last !== null && $blocks[$last]['bottom'] - $y < self::SAME_BLOCK) {
                $blocks[$last]['lines'][] = $text;
                $blocks[$last]['bottom'] = $y;
            } else {
                $blocks[] = ['top' => $y, 'bottom' => $y, 'lines' => [$text]];
            }
        }

        return $blocks;
    }

    /**
     * La data è stampata a metà altezza del blocco: vince quello con il centro più vicino.
     *
     * @param  list<array{top: float, bottom: float, lines: list<string>}>  $blocks
     * @return list<string>
     */
    private static function blockNear(array $blocks, float $y): array
    {
        $best = null;
        $bestDistance = INF;

        foreach ($blocks as $block) {
            $distance = abs(($block['top'] + $block['bottom']) / 2 - $y);

            if ($y <= $block['top'] + 4 && $y >= $block['bottom'] - 4 && $distance < $bestDistance) {
                [$best, $bestDistance] = [$block, $distance];
            }
        }

        return $best['lines'] ?? [];
    }

    /** @param  list<string>  $lines */
    private function movementDescription(array $lines): string
    {
        $text = implode(' ', $lines);

        if (preg_match('/^BONIFICO A CREDITO/i', $text) === 1) {
            $details = array_values(array_filter(array_slice($lines, 1), fn (string $line) => preg_match('/^rif\. ?\S{12,}$/i', $line) !== 1));
            $this->addContact(self::nameIn($details[0] ?? ''), 'cliente');

            return self::shorten('Da '.self::clean($details[0] ?? '').'; '.self::clean(implode(' ', array_slice($details, 1))));
        }

        if (preg_match('/^DISPOSIZIONI TELEMATICHE/i', $text) === 1) {
            $this->addContact(self::clean($lines[1] ?? ''), 'fornitore');
            $text = 'VS DISP. TELEMATICHE DIFTT '.implode(' ', array_slice($lines, 1));
        }

        return self::shorten((string) preg_replace(['/,?\s*TESS?\.?(NUM\.)?\d+/', '/\bMANDATO \S+.*$/'], '', self::clean($text)));
    }

    /**
     * Contabile di un bonifico ricevuto.
     *
     * @param  list<PdfLine>  $lines
     */
    private function readReceivedTransfer(array $lines): void
    {
        $transfer = self::firstLine($lines, '/^BONIFICO .*\+/');
        $amount = $transfer?->first(fn (PdfWord $word) => preg_match('/^\+?[\d.]+,\d\d\+?$/', $word->text) === 1);
        $day = self::operationDate($lines);

        if ($amount === null || $day === null) {
            return;
        }

        $senderAt = self::position($lines, '/ORDINATO DA /');
        $reasonAt = self::position($lines, '/RELATIVO A /');
        $sender = $senderAt === null ? '' : self::clean((string) preg_replace('/^.*?ORDINATO DA /', '', $lines[$senderAt]->text()));
        $address = $senderAt !== null && isset($lines[$senderAt + 1]) && ! str_contains($lines[$senderAt + 1]->text(), 'A FAVORE') ? self::clean($lines[$senderAt + 1]->text()) : null;
        $reason = $reasonAt === null ? '' : (string) preg_replace('/^.*?RELATIVO A /', '', $lines[$reasonAt]->text());

        for ($i = ($reasonAt ?? PHP_INT_MAX - 1) + 1; $i < ($senderAt ?? 0); $i++) {
            $reason .= ' '.$lines[$i]->text();
        }

        $this->singles[] = new StatementLine($day, self::shorten('Da '.$sender.'; '.self::clean($reason)), abs((int) StatementValue::cents($amount->text)));
        $this->addContact($sender, 'cliente', address: $address);
    }

    /**
     * Disposizione di pagamento: l'addebito e le sue commissioni.
     *
     * @param  list<PdfLine>  $lines
     */
    private function readPaymentOrder(array $lines): void
    {
        $day = self::operationDate($lines);

        if ($day === null) {
            return;
        }

        $labelAt = self::position($lines, '/^BENEFICIARIO - DESCRIZIONE/');
        $valuesLeft = ($labelAt === null ? null : $lines[$labelAt]->first(fn (PdfWord $word) => $word->left > 286)?->left - 4) ?? 294;
        $beneficiary = [];

        for ($i = $labelAt ?? PHP_INT_MAX; $i < count($lines); $i++) {
            $value = $lines[$i]->textBetween($valuesLeft);

            if (preg_match('/^(IBAN|CONTO PRESSO|RIF )/', $value) === 1 || str_starts_with($lines[$i]->text(), 'TIPO PAGAMENTO')) {
                break;
            }

            if ($value !== '') {
                $beneficiary[] = self::clean($value);
            }
        }

        $iban = null;

        foreach (array_slice($lines, $labelAt ?? 0) as $line) {
            $value = $line->textBetween($valuesLeft);

            if (str_starts_with($value, 'IBAN')) {
                $iban = Iban::find(substr($value, 4));
                break;
            }
        }

        $isFirst = true;

        foreach ($lines as $line) {
            $amount = $line->firstAmount();
            $hasDate = $line->first(fn (PdfWord $word) => $word->left > 400 && $word->isDate()) !== null;

            if ($amount === null || ! $hasDate || preg_match('/^(ADDEBITO|COMMISSION)/', $line->text()) !== 1) {
                continue;
            }

            $description = $isFirst ? 'VS DISP. TELEMATICHE DIFTT '.implode(' ', $beneficiary) : self::clean($line->textBetween(-INF, $amount->left));
            $this->singles[] = new StatementLine($day, self::shorten($description), -abs((int) StatementValue::cents($amount->text)));
            $isFirst = false;
        }

        $this->addContact($beneficiary[0] ?? '', 'fornitore', $iban);
    }

    private function statement(): ?ParsedStatement
    {
        $sections = array_filter($this->sections, fn (array $section) => $section['lines'] !== [] || $section['opening'] !== null);
        ksort($sections);
        $lines = array_merge(...array_values(array_map(fn (array $section) => $section['lines'], $sections)));
        $coveredMonths = array_flip(array_map(fn (StatementLine $line) => substr($line->bookedOn, 0, 7), $lines));

        // Le contabili di un mese già coperto da un estratto conto ripetono gli stessi movimenti
        $singles = array_values(array_filter($this->singles, fn (StatementLine $line) => ! isset($coveredMonths[substr($line->bookedOn, 0, 7)])));
        $partialMonths = array_values(array_unique(array_map(fn (StatementLine $line) => substr($line->bookedOn, 0, 7), $singles)));
        sort($partialMonths);
        $lines = [...$lines, ...$singles];

        if ($lines === []) {
            return null;
        }

        $lastDate = array_key_last($sections);

        return new ParsedStatement(
            lines: $lines,
            openingCents: $lastDate === null ? null : $sections[array_key_first($sections)]['opening'],
            closingCents: $lastDate === null ? null : $sections[$lastDate]['closing'],
            closingOn: $lastDate,
            sections: array_map(fn (string $date, array $section) => new StatementSection($date, $section['opening'], $section['closing']), array_keys($sections), array_values($sections)),
            partialMonths: $partialMonths,
            contacts: $this->contacts,
        );
    }

    private function addContact(string $name, string $role, ?string $iban = null, ?string $address = null): void
    {
        if (mb_strlen($name) >= 3) {
            $this->contacts[] = new DetectedContact($name, $role, $iban, $address);
        }
    }

    /**
     * La data dell'operazione sta sotto la sua etichetta, nella colonna di sinistra.
     *
     * @param  list<PdfLine>  $lines
     */
    private static function operationDate(array $lines): ?string
    {
        foreach ($lines as $index => $line) {
            if (preg_match('/^DATA( OPERAZIONE)?$/', $line->textBetween(-INF, 200)) !== 1) {
                continue;
            }

            foreach (array_slice($lines, $index + 1, 3) as $next) {
                $date = $next->first(fn (PdfWord $word) => $word->left < 200 && $word->isDate());

                if ($date !== null) {
                    return StatementValue::day($date->text);
                }
            }

            return null;
        }

        return null;
    }

    /** @param  list<PdfLine>  $lines */
    private static function firstLine(array $lines, string $pattern): ?PdfLine
    {
        $position = self::position($lines, $pattern);

        return $position === null ? null : $lines[$position];
    }

    /** @param  list<PdfLine>  $lines */
    private static function position(array $lines, string $pattern): ?int
    {
        foreach ($lines as $position => $line) {
            if (preg_match($pattern, $line->text()) === 1) {
                return $position;
            }
        }

        return null;
    }

    /** Il nome di chi paga, senza i riferimenti alla fattura che la banca gli scrive di seguito */
    private static function nameIn(string $text): string
    {
        $name = trim(preg_split('/\s+(?=(?:DOC\b|RIF\b|FT\b|FATT|CUP\b|CIG\b|NR?\.?\s?\d|\d{1,4}\/?A\b))/i', $text)[0] ?? '');

        // Alcune contabili ripetono il nome due volte
        return self::clean((string) preg_replace('/^(.{6,}?)\s+\1$/iu', '$1', $name));
    }

    private static function clean(string $text): string
    {
        return mb_strtoupper(trim((string) preg_replace(['/RIF\. ?(?=\S*\d)\S{14,}/i', '/\s+/u'], ['', ' '], $text)));
    }

    private static function shorten(string $text): string
    {
        return mb_substr(trim($text, " \t;"), 0, self::MAX_DESCRIPTION);
    }
}

<?php

namespace App\Domain\Treasury\Pdf;

/**
 * Il testo di un PDF della banca. Le parole le estrae il browser (public/vendor/pdfjs e billing/pdf-reader):
 * qui si ricompongono le righe, perché un PDF non sa che cosa sia una riga o una tabella.
 */
final readonly class PdfDocument
{
    public const FORMAT = 'newizard-pdf-1';

    /** Circa trecento pagine: oltre non è un estratto conto e la memoria non basterebbe */
    public const MAX_WORDS = 150000;

    /** Sotto questa lunghezza il PDF è una scansione: ha solo immagini */
    private const MIN_TEXT = 40;

    /** @param  list<PdfLine>  $lines */
    public function __construct(public array $lines) {}

    public static function isEncoded(string $head): bool
    {
        return str_starts_with(ltrim($head), '{"format":"'.self::FORMAT.'"');
    }

    /** @return self|null  null se il contenuto non è quello preparato dal browser */
    public static function decode(string $json): ?self
    {
        $data = json_decode($json, true, 8);

        if (! is_array($data) || ($data['format'] ?? null) !== self::FORMAT || ! is_array($data['words'] ?? null) || count($data['words']) > self::MAX_WORDS) {
            return null;
        }

        return self::fromWords($data['words']);
    }

    /** @param  array<mixed>  $words  [pagina, sinistra, destra, y, altezza, testo] */
    public static function fromWords(array $words): self
    {
        $pages = [];

        foreach ($words as $word) {
            if (! is_array($word) || count($word) !== 6 || ! is_string($word[5] ?? null) || trim($word[5]) === '' || array_filter(array_slice($word, 0, 5), is_numeric(...)) !== array_slice($word, 0, 5)) {
                continue;
            }

            [$page, $left, $right, $y, $height, $text] = $word;
            $pages[(int) $page][] = new PdfWord(mb_substr(trim($text), 0, 300), (float) $left, (float) $right, (float) $y, max((float) $height, 1.0));
        }

        ksort($pages);
        $lines = [];

        foreach ($pages as $page => $pageWords) {
            array_push($lines, ...self::linesOf($page, $pageWords));
        }

        return new self($lines);
    }

    public function text(): string
    {
        return implode("\n", array_map(fn (PdfLine $line) => $line->text(), $this->lines));
    }

    /** Un'immagine senza testo: non c'è niente da leggere */
    public function isScan(): bool
    {
        return mb_strlen(trim($this->text())) < self::MIN_TEXT;
    }

    /** @return array<int, list<PdfLine>> */
    public function pages(): array
    {
        $pages = [];

        foreach ($this->lines as $line) {
            $pages[$line->page][] = $line;
        }

        return $pages;
    }

    /**
     * @param  list<PdfWord>  $words
     * @return list<PdfLine>
     */
    private static function linesOf(int $page, array $words): array
    {
        usort($words, fn (PdfWord $a, PdfWord $b) => [$b->y, $a->left] <=> [$a->y, $b->left]);
        $groups = [];

        foreach ($words as $word) {
            $last = array_key_last($groups);

            if ($last !== null && abs($groups[$last][0]->y - $word->y) < $word->height * 0.4) {
                $groups[$last][] = $word;
            } else {
                $groups[] = [$word];
            }
        }

        $lines = [];

        foreach ($groups as $group) {
            $joined = self::joinBroken($group);

            if ($joined !== []) {
                $lines[] = new PdfLine($page, $group[0]->y, $group[0]->height, $joined);
            }
        }

        return $lines;
    }

    /**
     * Riunisce le parole che il PDF ha spezzato e i segni staccati dal loro importo, e toglie il simbolo dell'euro.
     *
     * @param  list<PdfWord>  $words
     * @return list<PdfWord>
     */
    private static function joinBroken(array $words): array
    {
        usort($words, fn (PdfWord $a, PdfWord $b) => $a->left <=> $b->left);
        $joined = [];

        foreach ($words as $word) {
            $last = array_key_last($joined);
            $previous = $last === null ? null : $joined[$last];
            $gap = $previous === null ? INF : $word->left - $previous->right;
            $isSign = fn (PdfWord $candidate) => preg_match('/^[+\-\x{2212}]$/u', $candidate->text) === 1;

            $belongsTogether = $previous !== null && (
                $gap < $word->height * 0.12
                || ($isSign($previous) && $word->isAmount() && $gap < $word->height * 1.5)
                || ($isSign($word) && $previous->isAmount() && $gap < $word->height)
            );

            if ($belongsTogether) {
                $joined[$last] = $previous->joinedWith($word);
            } else {
                $joined[] = $word;
            }
        }

        $joined = array_filter($joined, fn (PdfWord $word) => preg_match('/^(€|EUR)$/iu', $word->text) !== 1);

        return array_values(array_map(
            fn (PdfWord $word) => preg_match('/\d,\d\d/', $word->text) === 1 ? $word->withText(str_replace(['€', "\u{2212}"], ['', '-'], $word->text)) : $word,
            $joined,
        ));
    }
}

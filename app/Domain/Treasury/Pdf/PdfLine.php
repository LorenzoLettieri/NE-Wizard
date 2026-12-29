<?php

namespace App\Domain\Treasury\Pdf;

/**
 * Le parole di un PDF che stanno sulla stessa riga, da sinistra a destra.
 */
final readonly class PdfLine
{
    /** @param  list<PdfWord>  $words */
    public function __construct(
        public int $page,
        public float $y,
        public float $height,
        public array $words,
    ) {}

    public function text(): string
    {
        return self::join($this->words);
    }

    /** Il testo compreso tra due posizioni: serve a leggere una sola colonna */
    public function textBetween(float $from, float $to = INF): string
    {
        return self::join($this->wordsBetween($from, $to));
    }

    /** @return list<PdfWord> */
    public function wordsBetween(float $from, float $to = INF): array
    {
        return array_values(array_filter($this->words, fn (PdfWord $word) => $word->left >= $from && $word->left < $to));
    }

    /** @param  callable(PdfWord): bool  $matches */
    public function first(callable $matches): ?PdfWord
    {
        foreach ($this->words as $word) {
            if ($matches($word)) {
                return $word;
            }
        }

        return null;
    }

    /** @param  callable(PdfWord): bool  $matches */
    public function last(callable $matches): ?PdfWord
    {
        return (new self($this->page, $this->y, $this->height, array_reverse($this->words)))->first($matches);
    }

    public function firstAmount(): ?PdfWord
    {
        return $this->first(fn (PdfWord $word) => $word->isAmount());
    }

    /** @param  list<PdfWord>  $words */
    private static function join(array $words): string
    {
        return implode(' ', array_map(fn (PdfWord $word) => $word->text, $words));
    }
}

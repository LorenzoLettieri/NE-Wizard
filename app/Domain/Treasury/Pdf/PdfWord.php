<?php

namespace App\Domain\Treasury\Pdf;

/**
 * Una parola di un PDF con la sua posizione, in punti: x cresce verso destra, y verso l'alto.
 */
final readonly class PdfWord
{
    public function __construct(
        public string $text,
        public float $left,
        public float $right,
        public float $y,
        public float $height,
    ) {}

    public function isAmount(): bool
    {
        return preg_match('/^[+-]?(\d{1,3}(\.\d{3})+|\d+),\d{2}[+-]?$/', $this->text) === 1;
    }

    public function isDate(): bool
    {
        return preg_match('/^\d{1,2}[\/.\-]\d{1,2}([\/.\-](\d{4}|\d{2}))?$/', $this->text) === 1;
    }

    /** La parola che la segue sulla riga, attaccata a questa */
    public function joinedWith(self $next, string $glue = ''): self
    {
        return new self($this->text.$glue.$next->text, $this->left, $next->right, $this->y, $this->height);
    }

    public function withText(string $text): self
    {
        return new self($text, $this->left, $this->right, $this->y, $this->height);
    }
}

<?php

namespace App\Domain\Treasury;

/**
 * Uno degli estratti conto contenuti nello stesso PDF, con i suoi saldi.
 */
final readonly class StatementSection
{
    public function __construct(
        /** Y-m-d, data di chiusura */
        public string $closingOn,
        public ?int $openingCents,
        public ?int $closingCents,
    ) {}
}

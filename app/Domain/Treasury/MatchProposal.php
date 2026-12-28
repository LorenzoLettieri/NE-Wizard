<?php

namespace App\Domain\Treasury;

/**
 * Abbinamento suggerito. Diventa un pagamento solo se l'utente lo conferma.
 */
final readonly class MatchProposal
{
    /** @param  array<int, int>  $dues  id della rata => centesimi */
    public function __construct(
        public int $movementId,
        public array $dues,
        /** La causale cita le fatture, il cliente coincide e gli importi tornano */
        public bool $isStrong,
    ) {}
}

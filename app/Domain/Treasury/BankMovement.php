<?php

namespace App\Domain\Treasury;

use Carbon\CarbonImmutable;

/**
 * Movimento da abbinare. L'importo è senza segno: la direzione l'ha già decisa chi lo cerca.
 */
final readonly class BankMovement
{
    public function __construct(
        public int $id,
        public CarbonImmutable $bookedOn,
        public int $cents,
        public string $description,
    ) {}
}
